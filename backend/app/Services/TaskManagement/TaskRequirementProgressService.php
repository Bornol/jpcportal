<?php

namespace App\Services\TaskManagement;

use App\Models\Report;
use App\Models\Task;
use App\Models\TaskAssignment;
use App\Models\TaskAttachment;
use App\Models\TaskProgress;
use App\Models\TaskProgressAssessment;
use App\Models\TaskRequirement;
use App\Models\TaskRequirementResult;
use App\Models\TaskSubmission;
use App\Models\User;
use App\Services\ActivityLogs\ActivityLogService;
use App\Services\AiReports\Ai\AiReportPromptBuilder;
use App\Services\AiReports\Ai\Contracts\AiProvider;
use App\Services\AiReports\Ai\Contracts\AiRequest;
use App\Services\AiReports\Ai\JsonSchemaValidator;
use App\Services\AiReports\ReportTextExtractor;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Throwable;

/**
 * Single source of truth for evidence-based task progress.
 *
 * Employees never submit a percentage. Progress is derived from the task's
 * structured requirements and the AI's evidence assessment of the latest
 * submission/report. Every recalculation is persisted as an immutable
 * assessment plus one append-only `task_progress` history row.
 */
class TaskRequirementProgressService
{
    private const STATUS_COMPLETED = TaskProgressAssessment::STATUS_COMPLETED;

    private const STATUS_PARTIAL = TaskProgressAssessment::STATUS_PARTIALLY_COMPLETED;

    private const STATUS_REVISION = TaskProgressAssessment::STATUS_NEEDS_REVISION;

    private const STATUS_UNABLE = TaskProgressAssessment::STATUS_UNABLE_TO_VERIFY;

    private const STATUS_NOT_STARTED = TaskProgressAssessment::STATUS_NOT_STARTED;

    private const STATUS_NO_EVIDENCE = TaskProgressAssessment::STATUS_NO_EVIDENCE;

    public function __construct(
        private readonly AiProvider $provider,
        private readonly JsonSchemaValidator $validator,
        private readonly AiReportPromptBuilder $prompts,
        private readonly ReportTextExtractor $reportExtractor,
    ) {}

    /**
     * Ensure the task has active, normalised requirements.
     *
     * Requirements are authored through the task's `required_output`. When no
     * structured rows exist they are derived deterministically from that text;
     * weights default to an equal split and always total exactly 100.
     *
     * @return Collection<int, TaskRequirement>
     */
    public function ensureRequirements(Task $task): Collection
    {
        $requirements = $task->requirements()->where('is_active', true)->get();

        if ($requirements->isNotEmpty()) {
            return $this->normaliseWeights($requirements);
        }

        $descriptions = $this->splitRequirements((string) $task->required_output);

        if ($descriptions === []) {
            $descriptions = [trim((string) $task->title)];
        }

        if ($descriptions === []) {
            $descriptions = ['Complete the assigned task as specified.'];
        }

        $created = DB::transaction(function () use ($task, $descriptions) {
            $rows = collect();

            foreach (array_values($descriptions) as $index => $description) {
                $rows->push(TaskRequirement::query()->create([
                    'task_id' => $task->id,
                    'description' => mb_substr($description, 0, 2000),
                    'weight' => 0,
                    'position' => $index + 1,
                    'is_active' => true,
                ]));
            }

            return $rows;
        });

        return $this->normaliseWeights($created);
    }

    /**
     * Run a full assessment and persist the calculated progress.
     */
    public function assess(
        TaskAssignment $assignment,
        string $trigger = 'submission',
        ?TaskSubmission $submission = null,
        ?Report $report = null,
        ?User $actor = null,
    ): TaskProgressAssessment {
        $assignment->loadMissing('task');
        $task = $assignment->task;

        if (! $task instanceof Task) {
            throw new \RuntimeException('Cannot assess progress for an assignment without a task.');
        }

        $requirements = $this->ensureRequirements($task);

        // Evidence is scoped to the action that triggered the assessment so an
        // old report can never be presented as proof for a new submission (and
        // vice versa). Each run evaluates the exact evidence just supplied.
        if (str_starts_with($trigger, 'report')) {
            $submission = null;
            $report ??= $this->latestReport($assignment);
        } else {
            $report = null;
            $submission ??= $assignment->submissions()->latest('version')->first();
        }

        $evidence = $this->collectEvidence($assignment, $submission, $report);

        // A task submission may carry no written text (for example a file-only
        // or link-only hand-in). In that case the latest submitted report for
        // the same task is still valid evidence and must not be ignored, which
        // would wrongly reset verified progress to zero.
        if (! str_starts_with($trigger, 'report') && ! $evidence['sufficient']) {
            $fallbackReport = $this->latestReport($assignment);

            if ($fallbackReport instanceof Report) {
                $report = $fallbackReport;
                $evidence = $this->collectEvidence($assignment, $submission, $report);
            }
        }

        // Read the previous value from the database rather than the caller's
        // possibly stale model instance so each history row is accurate.
        $previous = (float) TaskAssignment::query()
            ->whereKey($assignment->id)
            ->value('progress_percentage');

        $payload = $this->requestAssessment($task, $requirements, $evidence);

        return DB::transaction(function () use (
            $assignment,
            $task,
            $requirements,
            $evidence,
            $payload,
            $previous,
            $trigger,
            $submission,
            $report,
            $actor,
        ) {
            $locked = TaskAssignment::query()->lockForUpdate()->findOrFail($assignment->id);

            // Compute contributions from validated statuses only. A missing
            // requirement result is treated as unverifiable, never as complete.
            $rows = [];
            $total = 0.0;
            $counts = [];

            foreach ($requirements as $requirement) {
                $result = $payload['requirements'][(string) $requirement->id] ?? null;
                $status = $result['status'] ?? self::STATUS_UNABLE;
                $ratio = (float) ($result['completion_ratio'] ?? 0);

                if ($status === self::STATUS_COMPLETED) {
                    $ratio = 1.0;
                } elseif ($status !== self::STATUS_PARTIAL) {
                    $ratio = 0.0;
                }

                $ratio = max(0.0, min(1.0, $ratio));
                $weight = (float) $requirement->weight;
                $contribution = round(($weight * $ratio) / 100, 2);
                $total += $contribution;
                $counts[$status] = ($counts[$status] ?? 0) + 1;

                $rows[] = [
                    'requirement_id' => $requirement->id,
                    'status' => $status,
                    'weight' => $weight,
                    'completion_ratio' => round($ratio, 4),
                    'contribution' => $contribution,
                    'evidence_reference' => $result['evidence'] ?? '',
                    'ai_explanation' => $result['explanation'] ?? '',
                    'confidence' => $result['confidence'] ?? $payload['confidence'],
                    'validated_at' => now(),
                ];
            }

            // $total is a fraction of 1 (weights sum to 100), so scaling by 100
            // yields the final percentage. When the AI provider fails we never
            // fabricate verification and we never wipe a previously verified
            // value: the stored progress is preserved and the run is recorded
            // as unable_to_verify.
            $providerFailed = $payload['source'] === 'system_fallback';

            // Saving a draft or attaching a document is not a submission. When
            // such an action carries no inspectable evidence yet, keep the last
            // verified percentage instead of resetting it to zero; the history
            // still records that a draft-save assessment ran.
            $draftWithoutEvidence = $trigger === 'report_draft_save' && ! $evidence['sufficient'];
            $preservePrevious = $providerFailed || $draftWithoutEvidence;

            $calculated = $preservePrevious
                ? round(min(100, max(0, $previous)), 2)
                : ($evidence['sufficient'] ? round(min(100, max(0, $total * 100)), 2) : 0.0);

            $overallStatus = $preservePrevious
                ? self::STATUS_UNABLE
                : $this->overallStatus($evidence['sufficient'], $counts, $calculated);

            $assessment = TaskProgressAssessment::query()->create([
                'task_id' => $task->id,
                'task_assignment_id' => $locked->id,
                'task_submission_id' => $submission?->id,
                'report_id' => $report?->id,
                'trigger' => $trigger,
                'status' => $overallStatus,
                'previous_progress' => $previous,
                'calculated_progress' => $calculated,
                'confidence' => $payload['confidence'],
                'assessment_source' => $payload['source'],
                'model' => $payload['model'],
                'ai_explanation' => $payload['summary'],
                'unsupported_claims' => $payload['unsupported_claims'],
                'recommendations' => $payload['next_steps'],
                'requirement_snapshot' => $rows,
                'evidence_summary' => [
                    'sources' => $evidence['sources'],
                    'characters' => $evidence['characters'],
                    'attachments' => $evidence['attachments'],
                    'sufficient' => $evidence['sufficient'],
                ],
            ]);

            foreach ($rows as $row) {
                TaskRequirementResult::query()->create([
                    'task_progress_assessment_id' => $assessment->id,
                    'task_requirement_id' => $row['requirement_id'],
                    'status' => $row['status'],
                    'weight' => $row['weight'],
                    'completion_ratio' => $row['completion_ratio'],
                    'contribution' => $row['contribution'],
                    'evidence_reference' => $row['evidence_reference'] ?: null,
                    'ai_explanation' => $row['ai_explanation'] ?: null,
                    'confidence' => $row['confidence'],
                    'validated_at' => $row['validated_at'],
                ]);
            }

            $fresh = $locked->fresh();
            $completedCount = $counts[self::STATUS_COMPLETED] ?? 0;
            $comment = sprintf(
                'AI requirement assessment: %s%% (%d/%d requirements verified).',
                number_format($calculated, 2),
                $completedCount,
                $requirements->count(),
            );

            TaskProgress::query()->create([
                'task_id' => $task->id,
                'task_assignment_id' => $locked->id,
                'employee_id' => $locked->employee_id,
                'previous_percentage' => $previous,
                'new_percentage' => $calculated,
                'status' => 'in_progress',
                'comment' => $comment,
                'updated_by' => $actor?->id,
                'task_progress_assessment_id' => $assessment->id,
                'related_report_id' => $report?->id,
                'assessment_source' => $payload['source'],
                'details' => [
                    'trigger' => $trigger,
                    'assessment_status' => $overallStatus,
                    'requirement_counts' => $counts,
                    'sufficient_evidence' => $evidence['sufficient'],
                ],
            ]);

            $attributes = [
                'progress_percentage' => $calculated,
                'completed_at' => null,
            ];

            if (in_array($fresh->status, ['assigned', 'accepted'], true)) {
                $attributes['status'] = 'in_progress';
            }

            $fresh->update($attributes);

            app(TaskService::class)->syncAggregateStatus($task);

            $logUser = $actor ?? $fresh->employee?->user;
            app(ActivityLogService::class)->log(
                $logUser,
                'task.progress_assessed',
                $task,
                $comment,
                [
                    'task_code' => $task->task_code,
                    'assignment_id' => $locked->id,
                    'assessment_id' => $assessment->id,
                    'previous_percentage' => $previous,
                    'new_percentage' => $calculated,
                    'trigger' => $trigger,
                ],
            );

            return $assessment->load('results.requirement');
        });
    }

    /**
     * Trigger assessment from a submitted report without blocking existing
     * report workflows when the AI provider is temporarily unavailable.
     */
    public function assessForReport(Report $report, string $trigger = 'report_submission'): ?TaskProgressAssessment
    {
        if ($report->task_id === null || $report->employee_id === null) {
            return null;
        }

        $assignment = TaskAssignment::query()
            ->where('task_id', $report->task_id)
            ->where('employee_id', $report->employee_id)
            ->first();

        if (! $assignment instanceof TaskAssignment) {
            return null;
        }

        return $this->assess(
            $assignment,
            $trigger,
            $assignment->submissions()->latest('version')->first(),
            $report,
            $report->employee?->user,
        );
    }

    /**
     * Read model for the employee/reviewer UI.
     *
     * @return array<string, mixed>
     */
    public function present(TaskAssignment $assignment): array
    {
        $assignment->loadMissing(['task.requirements', 'assessments.results.requirement', 'employee']);
        $task = $assignment->task;
        $requirements = $task instanceof Task ? $this->ensureRequirements($task) : collect();
        $latest = $assignment->assessments()->with('results.requirement')->latest('id')->first();

        $results = $latest?->results?->keyBy('task_requirement_id') ?? collect();
        $requirementRows = $requirements->map(function (TaskRequirement $requirement) use ($results) {
            /** @var TaskRequirementResult|null $result */
            $result = $results->get($requirement->id);

            return [
                'id' => $requirement->id,
                'description' => $requirement->description,
                'weight' => (float) $requirement->weight,
                'status' => $result?->status ?? self::STATUS_NOT_STARTED,
                'completion_ratio' => $result ? (float) $result->completion_ratio : 0.0,
                'contribution' => $result ? (float) $result->contribution : 0.0,
                'evidence_reference' => $result?->evidence_reference,
                'ai_explanation' => $result?->ai_explanation,
                'confidence' => $result?->confidence !== null ? (float) $result->confidence : null,
                'validated_at' => $result?->validated_at?->toIso8601String(),
            ];
        })->values();

        $counts = [
            self::STATUS_COMPLETED => 0,
            self::STATUS_PARTIAL => 0,
            self::STATUS_NOT_STARTED => 0,
            self::STATUS_REVISION => 0,
            self::STATUS_UNABLE => 0,
        ];

        foreach ($requirementRows as $row) {
            $counts[$row['status']] = ($counts[$row['status']] ?? 0) + 1;
        }

        $history = $assignment->assessments()
            ->withCount('results')
            ->latest('id')
            ->limit(20)
            ->get()
            ->map(fn (TaskProgressAssessment $assessment) => [
                'id' => $assessment->id,
                'status' => $assessment->status,
                'previous_progress' => (float) $assessment->previous_progress,
                'calculated_progress' => (float) $assessment->calculated_progress,
                'trigger' => $assessment->trigger,
                'source' => $assessment->assessment_source,
                'confidence' => $assessment->confidence !== null ? (float) $assessment->confidence : null,
                'explanation' => $assessment->ai_explanation,
                'report_id' => $assessment->report_id,
                'submission_id' => $assessment->task_submission_id,
                'reviewer_confirmation' => $assessment->reviewer_confirmation,
                'assessed_at' => $assessment->created_at?->toIso8601String(),
            ]);

        return [
            'assignment_id' => $assignment->id,
            'task_id' => $assignment->task_id,
            'verified_progress' => (float) $assignment->progress_percentage,
            'status' => $latest?->status ?? self::STATUS_NOT_STARTED,
            'ai_explanation' => $latest?->ai_explanation,
            'confidence' => $latest?->confidence !== null ? (float) $latest->confidence : null,
            'last_assessed_at' => $latest?->created_at?->toIso8601String(),
            'next_steps' => $latest?->recommendations ?? [],
            'unsupported_claims' => $latest?->unsupported_claims ?? [],
            'counts' => $counts,
            'requirements' => $requirementRows,
            'history' => $history,
            'assessment_id' => $latest?->id,
            'advisory_label' => 'AI Evidence-Based Progress Assessment',
            'disclaimer' => 'Progress counts only requirements supported by submitted evidence. Employees cannot set the percentage manually.',
        ];
    }

    /**
     * Record a reviewer's confirmation or rejection of an assessment.
     */
    public function confirm(
        TaskProgressAssessment $assessment,
        User $reviewer,
        string $decision,
        ?string $notes = null,
    ): TaskProgressAssessment {
        $assessment->update([
            'reviewer_confirmation' => $decision,
            'reviewed_by' => $reviewer->id,
            'reviewer_notes' => $notes,
            'confirmed_at' => now(),
        ]);

        app(ActivityLogService::class)->log(
            $reviewer,
            'task.assessment_reviewed',
            $assessment->task,
            "Assessment #{$assessment->id} {$decision}.",
            ['assessment_id' => $assessment->id, 'decision' => $decision],
        );

        return $assessment->fresh('results.requirement');
    }

    /**
     * @param  Collection<int, TaskRequirement>  $requirements
     * @return Collection<int, TaskRequirement>
     */
    private function normaliseWeights(Collection $requirements): Collection
    {
        if ($requirements->isEmpty()) {
            return $requirements;
        }

        $weights = $requirements->map(fn (TaskRequirement $r) => max(0, (float) $r->weight));
        $explicitTotal = $weights->sum();
        $missing = $weights->filter(fn (float $w) => $w <= 0)->count();

        /** @var list<float> $normalised */
        $normalised = [];

        if ($explicitTotal <= 0) {
            $equal = round(100 / $requirements->count(), 2);
            $normalised = array_fill(0, $requirements->count(), $equal);
        } elseif ($missing === 0) {
            $normalised = $weights->map(fn (float $w) => round(($w / $explicitTotal) * 100, 2))->all();
        } else {
            $remaining = max(0, 100 - $explicitTotal);
            $share = $remaining > 0 ? round($remaining / $missing, 2) : 0;
            $normalised = $weights->map(fn (float $w) => $w > 0 ? round($w, 2) : $share)->all();
        }

        // Force the total to exactly 100 by adjusting the final row.
        $sum = array_sum($normalised);
        $normalised[count($normalised) - 1] = round($normalised[count($normalised) - 1] + (100 - $sum), 2);

        foreach ($requirements->values() as $index => $requirement) {
            $value = max(0, $normalised[$index]);

            if (abs((float) $requirement->weight - $value) > 0.001) {
                $requirement->update(['weight' => $value]);
            }
        }

        return $requirements->map(fn (TaskRequirement $r) => $r->fresh())->values();
    }

    /**
     * @return list<string>
     */
    private function splitRequirements(string $raw): array
    {
        $raw = trim(str_replace(["\r\n", "\r"], "\n", $raw));

        if ($raw === '') {
            return [];
        }

        $parts = preg_split('/\n+|;\s*/u', $raw) ?: [];

        if (count($parts) === 1) {
            $parts = preg_split('/(?<=[.!?])\s+/u', $raw) ?: $parts;
        }

        return collect($parts)
            ->map(fn (string $part) => trim(preg_replace('/^[\s\-\*\x{2022}\d\.\)\[\]x]+/u', '', $part) ?? ''))
            ->filter(fn (string $part) => mb_strlen($part) >= 3)
            ->unique()
            ->values()
            ->all();
    }

    /**
     * @param  Collection<int, TaskRequirement>  $requirements
     * @return array{
     *   requirements: array<string, array<string, mixed>>,
     *   confidence: float,
     *   summary: string,
     *   unsupported_claims: list<string>,
     *   next_steps: list<string>,
     *   source: string,
     *   model: string|null
     * }
     */
    private function requestAssessment(Task $task, Collection $requirements, array $evidence): array
    {
        if (! $evidence['sufficient']) {
            return [
                'requirements' => [],
                'confidence' => 0.0,
                'summary' => 'No inspectable submission evidence is available. Requirements remain unverified and progress was not credited.',
                'unsupported_claims' => [],
                'next_steps' => ['Submit a detailed report, document or verifiable link that addresses each requirement.'],
                'source' => 'system',
                'model' => null,
            ];
        }

        $blocks = $requirements->map(fn (TaskRequirement $r) => [
            'id' => $r->id,
            'description' => $r->description,
            'weight' => (float) $r->weight,
        ])->values()->all();

        $request = new AiRequest(
            model: (string) config('ai_reports.ai.model', 'jpc-analysis-v1'),
            maxTokens: (int) config('ai_reports.ai.http.max_tokens', 2048),
            temperature: (float) config('ai_reports.ai.http.temperature', 0.1),
            expectJson: true,
            metadata: ['analysis_type' => 'requirement_assessment'],
        );

        try {
            $completion = $this->provider->complete(
                $this->prompts->systemRules(),
                $this->prompts->requirementAssessmentPrompt(
                    $evidence['text'],
                    $blocks,
                    $this->taskContext($task),
                ),
                $request,
            );

            $payload = $this->validator->requirementAssessment(
                $this->validator->decode($completion->text),
                $requirements->pluck('id')->all(),
            );

            return [
                'requirements' => $payload['requirements'],
                'confidence' => $payload['confidence'],
                'summary' => $payload['summary'] !== '' ? $payload['summary'] : 'AI requirement assessment completed.',
                'unsupported_claims' => $payload['unsupported_claims'],
                'next_steps' => $payload['next_steps'],
                'source' => 'ai',
                'model' => $completion->model,
            ];
        } catch (Throwable $exception) {
            report($exception);

            // Never fabricate verification on a provider/schema failure. Every
            // requirement stays unverified and the previous progress is kept.
            return [
                'requirements' => [],
                'confidence' => 0.0,
                'summary' => 'AI assessment could not be completed. No requirement was credited; previous progress was preserved.',
                'unsupported_claims' => [],
                'next_steps' => ['Retry the assessment after the AI service is available.'],
                'source' => 'system_fallback',
                'model' => null,
            ];
        }
    }

    /**
     * @return array{
     *   text: string,
     *   sufficient: bool,
     *   sources: list<string>,
     *   characters: int,
     *   attachments: list<string>
     * }
     */
    private function collectEvidence(TaskAssignment $assignment, ?TaskSubmission $submission, ?Report $report): array
    {
        $parts = [];
        $sources = [];
        $attachments = [];

        if ($submission instanceof TaskSubmission) {
            $sources[] = 'task_submission';
            $parts[] = 'Submission version: '.$submission->version;

            if (filled($submission->written_response)) {
                $parts[] = "Written response:\n".trim((string) $submission->written_response);
            }

            if (filled($submission->notes)) {
                $parts[] = "Submission notes:\n".trim((string) $submission->notes);
            }

            if (filled($submission->url)) {
                $parts[] = "Shared link: ".trim((string) $submission->url);
            }

            foreach ($submission->attachments as $attachment) {
                $attachments[] = $attachment->file_name;
                $parts[] = $this->attachmentEvidence($attachment);
            }
        }

        if ($report instanceof Report) {
            $sources[] = 'report';
            try {
                $extracted = $this->reportExtractor->extract($report);
                if (filled($extracted['text'] ?? null)) {
                    $parts[] = "Report #{$report->id} ({$report->title}):\n".$extracted['text'];
                }
            } catch (Throwable) {
                $fields = array_filter([
                    $report->content,
                    $report->accomplishments,
                    $report->completed_tasks_summary,
                    $report->next_plans,
                ], fn ($value) => is_string($value) && trim($value) !== '');

                if ($fields !== []) {
                    $parts[] = "Report #{$report->id} ({$report->title}):\n".implode("\n", $fields);
                }
            }

            foreach ($report->files as $file) {
                $attachments[] = $file->original_filename ?? $file->file_name;
                $parts[] = 'Report attachment: '.($file->original_filename ?? $file->file_name).' (content handled by the report OCR pipeline).';
            }
        }

        $text = trim(implode("\n\n", array_filter($parts)));
        $meaningful = mb_strlen($text);

        // File names and empty submission shells are not evidence.
        if ($submission instanceof TaskSubmission) {
            $meaningful = mb_strlen(trim(implode("\n", array_filter([
                (string) $submission->written_response,
                (string) $submission->notes,
                (string) $submission->url,
            ]))));

            foreach ($submission->attachments as $attachment) {
                if ($attachment->mime_type === null || str_starts_with((string) $attachment->mime_type, 'text/')) {
                    $meaningful += mb_strlen($this->attachmentEvidence($attachment));
                }
            }
        }

        if ($report instanceof Report && (filled($report->content) || filled($report->accomplishments))) {
            $meaningful += 80;
        }

        $sufficient = $meaningful >= 40;

        if (! $sufficient) {
            $text = $text !== ''
                ? $text
                : 'No submission evidence is available.';
        }

        return [
            'text' => $text,
            'sufficient' => $sufficient,
            'sources' => array_values(array_unique($sources)),
            'characters' => mb_strlen($text),
            'attachments' => array_values(array_unique(array_filter($attachments))),
        ];
    }

    private function attachmentEvidence(TaskAttachment $attachment): string
    {
        $label = 'Uploaded document: '.$attachment->file_name;
        $mime = (string) $attachment->mime_type;

        if (str_starts_with($mime, 'text/') || in_array(strtolower(pathinfo((string) $attachment->file_name, PATHINFO_EXTENSION)), ['txt', 'csv', 'md', 'json'], true)) {
            try {
                if (Storage::disk('local')->exists($attachment->file_path)) {
                    $content = Storage::disk('local')->get($attachment->file_path);

                    return $label."\n".mb_substr(trim((string) $content), 0, 10000);
                }
            } catch (Throwable) {
                // Fall through to the metadata-only reference.
            }
        }

        return $label.' (document content is not text-extractable; the filename alone is not treated as proof of completion).';
    }

    private function latestReport(TaskAssignment $assignment): ?Report
    {
        return Report::query()
            ->where('task_id', $assignment->task_id)
            ->where('employee_id', $assignment->employee_id)
            ->whereNotIn('status', ['draft', 'cancelled'])
            ->with('files')
            ->latest('submitted_at')
            ->latest('id')
            ->first();
    }

    /**
     * @param  array<string, int>  $counts
     */
    private function overallStatus(bool $sufficient, array $counts, float $calculated): string
    {
        if (! $sufficient) {
            return self::STATUS_NO_EVIDENCE;
        }

        $completed = $counts[self::STATUS_COMPLETED] ?? 0;
        $partial = $counts[self::STATUS_PARTIAL] ?? 0;
        $revision = $counts[self::STATUS_REVISION] ?? 0;
        $unable = $counts[self::STATUS_UNABLE] ?? 0;
        $notStarted = $counts[self::STATUS_NOT_STARTED] ?? 0;

        if ($completed > 0 && $partial === 0 && $revision === 0 && $unable === 0 && $notStarted === 0 && $calculated >= 99.99) {
            return self::STATUS_COMPLETED;
        }

        if ($completed > 0 || $partial > 0) {
            return self::STATUS_PARTIAL;
        }

        if ($revision > 0) {
            return self::STATUS_REVISION;
        }

        if ($unable > 0) {
            return self::STATUS_UNABLE;
        }

        return self::STATUS_NOT_STARTED;
    }

    private function taskContext(Task $task): string
    {
        $lines = [trim((string) $task->title)];

        if (filled((string) $task->description)) {
            $lines[] = trim((string) $task->description);
        }

        if (filled((string) $task->required_output)) {
            $lines[] = "Required output:\n".trim((string) $task->required_output);
        }

        return implode("\n", array_values(array_filter($lines)));
    }
}
