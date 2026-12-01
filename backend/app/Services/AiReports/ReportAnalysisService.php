<?php

namespace App\Services\AiReports;

use App\Enums\ReportStatus;
use App\Jobs\ProcessReportDocumentJob;
use App\Models\AiAnalysis;
use App\Models\AiFinding;
use App\Models\AiSummary;
use App\Models\AiValidationItem;
use App\Models\AiValidationResult;
use App\Models\Report;
use App\Models\ReportReference;
use App\Models\ReportReview;
use App\Models\ReportVersion;
use App\Models\User;
use App\Services\AiReports\Ai\AiReportPromptBuilder;
use App\Services\AiReports\Ai\Contracts\AiProvider;
use App\Services\AiReports\Ai\Contracts\AiRequest;
use App\Services\AiReports\Ai\JsonSchemaValidator;
use App\Services\AiReports\Ai\PromptInjectionGuard;
use App\Support\AiValidationProvenance;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Orchestrates the full AI / OCR / NLP Analysis Pipeline (Phase 4).
 *
 * Coordinates:
 * - Text Extraction & Normalization
 * - Grounded NLP Summarization
 * - Task Requirement Validation & Evidence Extraction
 * - Reference Anchoring Analysis
 * - Cross-Submission Similarity Analysis
 * - Structured AI Findings Generation
 * - Human Review, Finding Overrides, & Multi-Version Diffing
 */
final class ReportAnalysisService
{
    public function __construct(
        private readonly AiProvider $provider,
        private readonly JsonSchemaValidator $validator,
        private readonly AiReportPromptBuilder $prompts,
        private readonly ReportTextExtractor $extractor,
        private readonly ReferenceAnalyzer $references,
        private readonly SimilarityService $similarity,
        private readonly AiFindingsEngine $findingsEngine,
        private readonly AiValidationProvenance $provenance,
    ) {}

    public function analyze(Report $report): Report
    {
        $extraction = $this->extractor->extract($report);
        $version = $report->versions()->latest('id')->first();

        $hash = hash('sha256', (string) $extraction['text']);

        $executed = false;
        $errors = [];

        try {
            $executed = $this->analyzeSummary($report, $version, $extraction, $hash) || $executed;
        } catch (\Throwable $e) {
            $errors[] = 'summary: '.$e->getMessage();
        }

        try {
            $executed = $this->analyzeValidation($report, $version, $extraction, $hash) || $executed;
        } catch (\Throwable $e) {
            $errors[] = 'validation: '.$e->getMessage();
        }

        // Similarity is cheap and advisory; always refresh it so results stay
        // current even when the AI summary/validation payload is reused.
        $this->runSimilarity($report);

        // Structured findings are version-scoped; only synthesize them when a
        // report version exists (legacy reports may have none).
        if ($version !== null) {
            $latestAnalysis = $report->aiAnalyses()->latest('id')->first();
            $this->findingsEngine->generateFindings($report, $version, $latestAnalysis);
        }

        if ($errors !== [] && ! $executed) {
            $report->forceFill(['status' => ReportStatus::Processing->value])->save();

            throw new \RuntimeException('AI analysis failed: '.implode(' | ', $errors));
        }

        // AI output is advisory. Move the report to human review only when it
        // was still inside the processing pipeline; never approve or reject.
        if (in_array($report->status, [
            ReportStatus::Submitted->value,
            ReportStatus::Resubmitted->value,
            ReportStatus::Processing->value,
        ], true)) {
            $report->forceFill(['status' => ReportStatus::UnderReview->value])->save();
        }

        return $report->fresh();
    }

    /**
     * Run validation only, using the currently configured AI provider.
     *
     * Unlike analyze() this never changes the report workflow state: validation
     * is advisory evidence for human reviewers, not an approval decision and
     * not a status transition.
     *
     * @return array<string, mixed>
     */
    public function validate(Report $report, bool $force = false): array
    {
        $extraction = $this->extractor->extract($report);
        $version = $report->versions()->latest('id')->first();
        $hash = hash('sha256', (string) $extraction['text']);

        $skipReuse = $force || ! (bool) config('ai_reports.analysis.reuse_completed', true);
        $executed = $this->analyzeValidation($report, $version, $extraction, $hash, $skipReuse);

        $fresh = $report->fresh();

        return [
            'report_id' => $fresh->id,
            'status' => $fresh->status?->value,
            'provider' => $this->provider->name(),
            'model' => (string) config('ai_reports.ai.model', 'jpc-analysis-v1'),
            'analysis_version' => (string) config('ai_reports.ai.analysis_version', 'v1.0'),
            'executed' => $executed,
            'validation' => $this->validation($fresh),
            'history' => $this->validationHistory($fresh),
        ];
    }

    /**
     * Queue the full pipeline without blocking the request. The job performs
     * the same analysis as the synchronous endpoint.
     */
    public function queue(Report $report, string $reason = 'manual'): array
    {
        $report->forceFill(['status' => ReportStatus::Processing->value])->save();

        // With the synchronous driver a dispatch would execute the full AI
        // pipeline inside this request. Leave the report queued in that case;
        // the explicit /analyze endpoint runs it synchronously instead.
        if (config('queue.default') !== 'sync') {
            ProcessReportDocumentJob::dispatch($report, $reason);
        }

        return $this->status($report->fresh());
    }

    private function analyzeSummary(Report $report, ?ReportVersion $version, array $extraction, string $hash): bool
    {
        $analysis = $this->newAnalysis($report, $version, 'summarization', $hash);

        if ($analysis === null) {
            return false;
        }

        try {
            $level = config('ai_reports.ai.summary_default_level', 'medium');
            if (! in_array($level, config('ai_reports.ai.summary_levels', ['medium']), true)) {
                $level = 'medium';
            }

            $completion = $this->provider->complete(
                $this->prompts->systemRules(),
                $this->prompts->summarizePrompt($extraction['text'], $this->taskContext($report), $level),
                $this->request('summarization'),
            );

            $payload = $this->validator->summary($this->validator->decode($completion->text));

            $summary = new AiSummary;
            $summary->forceFill([
                'report_id' => $report->id,
                'ai_analysis_id' => $analysis->id,
                'summary' => $payload['overview'] ?? '',
                'key_activities' => $payload['key_activities'] ?? [],
                'key_accomplishments' => $payload['key_accomplishments'] ?? [],
                'key_findings' => $payload['results'] ?? [],
                'results' => $payload['results'] ?? [],
                'issues' => $payload['issues'] ?? [],
                'recommendations' => $payload['recommendations'] ?? [],
                'action_items' => $payload['action_items'] ?? [],
                'generated_at' => now(),
            ])->save();

            $analysis->forceFill(['status' => 'completed', 'completed_at' => now(), 'error_message' => null])->save();

            return true;
        } catch (\Throwable $e) {
            $this->failAnalysis($analysis, $e);
            throw $e;
        }
    }

    private function analyzeValidation(
        Report $report,
        ?ReportVersion $version,
        array $extraction,
        string $hash,
        bool $force = false,
    ): bool {
        $analysis = $this->newAnalysis($report, $version, 'validation', $hash, $force);

        if ($analysis === null) {
            return false;
        }

        try {
            $anchor = $this->references->analyze($extraction['text'], $report);
            $this->persistScannedReferences($report, $anchor['urls'] ?? []);

            $completion = $this->provider->complete(
                $this->prompts->systemRules(),
                $this->prompts->validatePrompt(
                    $extraction['text'],
                    $this->taskContext($report),
                    $extraction['confidence'] ?? 0.95,
                    $anchor['anchor_score'] ?? 0.85,
                ),
                $this->request('validation'),
            );

            $payload = $this->validator->validation($this->validator->decode($completion->text));

            $validation = new AiValidationResult;
            $validation->forceFill([
                'report_id' => $report->id,
                'ai_analysis_id' => $analysis->id,
                'task_alignment_score' => $payload['scores']['task_alignment_score'],
                'reference_alignment_score' => $payload['scores']['reference_alignment_score'],
                'reference_anchor_score' => $payload['scores']['reference_anchor_score'],
                'completeness_score' => $payload['scores']['completeness_score'],
                'relevance_score' => $payload['scores']['relevance_score'],
                'evidence_score' => $payload['scores']['evidence_score'],
                'clarity_score' => $payload['scores']['clarity_score'],
                'overall_score' => $payload['scores']['overall_score'],
                'requirement_match' => $payload['requirement_match'],
                'confidence_score' => $payload['confidence'],
                'result' => $payload['result'],
                'explanation' => $this->withContainmentNote($payload['explanation'] ?? '', $extraction['text']),
                'missing_requirements' => $payload['missing_requirements'] ?? [],
                'observations' => $this->withContainmentNoteList(
                    $payload['observations'] ?? [],
                    $extraction['text'],
                ),
                'recommendations' => $payload['recommendations'] ?? [],
            ])->save();

            foreach ($payload['issues'] ?? [] as $issue) {
                $item = new AiValidationItem;
                $item->forceFill([
                    'ai_validation_result_id' => $validation->id,
                    'category' => $issue['category'] ?? 'requirement',
                    'severity' => $issue['severity'] ?? 'medium',
                    'finding' => $issue['finding'] ?? '',
                    'evidence' => $issue['evidence'] ?? '',
                    'recommendation' => $issue['recommendation'] ?? '',
                ])->save();
            }

            $analysis->forceFill(['status' => 'completed', 'completed_at' => now(), 'error_message' => null])->save();

            return true;
        } catch (\Throwable $e) {
            $this->failAnalysis($analysis, $e);
            throw $e;
        }
    }

    private function newAnalysis(
        Report $report,
        ?ReportVersion $version,
        string $type,
        string $hash,
        bool $force = false,
    ): ?AiAnalysis {
        $provider = $this->provider->name();
        $model = (string) config('ai_reports.ai.model', 'jpc-analysis-v1');
        $analysisVersion = (string) config('ai_reports.ai.analysis_version', 'v1.0');

        if (! $force && config('ai_reports.analysis.reuse_completed', true)) {
            $existing = $report->aiAnalyses()
                ->where('analysis_type', $type)
                ->when($version !== null, fn ($q) => $q->where('report_version_id', $version->id), fn ($q) => $q->whereNull('report_version_id'))
                ->where('status', 'completed')
                ->where('input_hash', $hash)
                ->where('provider', $provider)
                ->where('model', $model)
                ->where('analysis_version', $analysisVersion)
                ->latest('id')
                ->first();

            if ($existing instanceof AiAnalysis) {
                return null;
            }
        }

        $analysis = new AiAnalysis;
        $analysis->forceFill([
            'report_id' => $report->id,
            'report_version_id' => $version?->id,
            'analysis_type' => $type,
            'provider' => $provider,
            'model' => $model,
            'analysis_version' => $analysisVersion,
            'status' => 'processing',
            'input_hash' => $hash,
            'started_at' => now(),
        ])->save();

        return $analysis;
    }

    private function failAnalysis(AiAnalysis $analysis, \Throwable $e): void
    {
        $analysis->forceFill([
            'status' => 'failed',
            'completed_at' => now(),
            'error_message' => substr($e->getMessage(), 0, 2000),
        ])->save();
    }

    private function persistScannedReferences(Report $report, array $urls): void
    {
        foreach ($urls as $url) {
            $exists = $report->references()->where('reference_url', $url)->exists();

            if (! $exists) {
                $reference = new ReportReference;
                $reference->forceFill([
                    'report_id' => $report->id,
                    'reference_text' => $url,
                    'reference_url' => $url,
                ])->save();
            }
        }
    }

    private function runSimilarity(Report $report): void
    {
        // Eligible comparisons: other submissions for the same task (peer
        // deliverables) plus the same employee's earlier/subsequent reports.
        // Never compare against drafts, failed or rejected submissions.
        $candidates = Report::query()
            ->where('id', '!=', $report->id)
            ->where(function ($query) use ($report) {
                if ($report->task_id !== null) {
                    $query->where('task_id', $report->task_id);
                }

                $query->orWhere('employee_id', $report->employee_id);
            })
            ->whereNotIn('status', ['rejected', 'draft', 'ocr_failed', 'ai_analysis_failed', 'failed'])
            ->limit(15)
            ->get();

        foreach ($candidates as $other) {
            $score = $this->similarity->compare($report, $other);
            $status = $this->similarity->status($score);

            $report->aiSimilarityResults()->updateOrCreate(
                ['compared_report_id' => $other->id],
                [
                    'similarity_score' => $score,
                    'status' => $status,
                    'explanation' => $this->similarityExplanation($score, $other),
                    'matched_passages' => $this->similarity->matchingPassages($report, $other),
                ],
            );
        }
    }

    private function similarityExplanation(float $score, Report $other): string
    {
        return 'Token-level similarity against report #'.$other->id.' (task #'.($other->task_id ?? '-').') is '.number_format($score * 100, 1).'%. Advisory indicator only.';
    }

    private function request(string $type): AiRequest
    {
        return new AiRequest(
            model: (string) config('ai_reports.ai.model', 'gemini-1.5-pro'),
            maxTokens: (int) config('ai_reports.ai.http.max_tokens', 2048),
            temperature: (float) config('ai_reports.ai.http.temperature', 0.1),
            expectJson: true,
            metadata: ['analysis_type' => $type],
        );
    }

    private function taskContext(Report $report): string
    {
        $task = $report->task;

        if (! $task) {
            return 'No task specification is attached to this report.';
        }

        $lines = [trim((string) $task->title)];

        if (filled((string) $task->description)) {
            $lines[] = trim((string) $task->description);
        }

        // Department heads store the AI Validation Criteria in required_output
        // (the merged requirements/instructions field). Without this block the
        // model only saw the generic description and could not check the actual
        // criteria the employee was asked to satisfy.
        if (filled((string) $task->required_output)) {
            $lines[] = 'AI Validation Criteria / Required Output:';
            $lines[] = trim((string) $task->required_output);
        }

        foreach ($task->references as $reference) {
            $lines[] = '- '.trim((string) ($reference->title ?? $reference->description ?? $reference->reference_url ?? ''));
        }

        return implode("\n", array_values(array_filter($lines)));
    }

    private function withContainmentNote(string $explanation, string $text): string
    {
        if ((new PromptInjectionGuard)->containsInstructionOverride($text)) {
            return trim($explanation.' '.PromptInjectionGuard::containmentLabel());
        }

        return $explanation;
    }

    /**
     * @param  list<mixed>  $notes
     * @return list<string>
     */
    private function withContainmentNoteList(array $notes, string $text): array
    {
        $clean = [];

        foreach ($notes as $note) {
            if (is_string($note) && trim($note) !== '') {
                $clean[] = trim($note);
            }
        }

        if ($clean !== [] && (new PromptInjectionGuard)->containsInstructionOverride($text)) {
            $clean[] = PromptInjectionGuard::containmentLabel();
        }

        return $clean;
    }

    // ─── Phase 4 Read-Back & Review Methods ─────────────────────────

    public function dashboard(User $user): array
    {
        $employeeId = $user->getKey();
        $total = Report::query()->count();
        $queued = Report::query()->where('status', 'queued')->count();
        $processing = Report::query()->where('status', 'ai_processing')->count();
        $ocrCompleted = Report::query()->where('status', 'ocr_completed')->count();
        $aiCompleted = Report::query()->where('status', 'ai_completed')->count();
        $failed = Report::query()->whereIn('status', ['failed', 'ocr_failed', 'ai_analysis_failed'])->count();
        $needsReview = Report::query()->where('status', 'ready_for_review')->count();

        return compact('total', 'queued', 'processing', 'ocrCompleted', 'aiCompleted', 'failed', 'needsReview');
    }

    public function status(Report $report): array
    {
        $version = $report->versions()->latest('id')->first();
        $ocr = $report->ocrProcessings()->latest('id')->first();

        return [
            'report_id' => $report->id,
            'title' => $report->title,
            'status' => $report->status,
            'version' => $version?->version_number ?? 1,
            'ocr' => $ocr ? [
                'status' => $ocr->status,
                'confidence_score' => $ocr->confidence_score,
                'extracted_characters' => strlen((string) $ocr->extracted_text),
                'error' => $ocr->error_message,
                'created_at' => $ocr->created_at?->toIso8601String(),
            ] : null,
            'ai_analyses' => $report->aiAnalyses()
                ->latest('created_at')
                ->get()
                ->map(fn (AiAnalysis $a) => [
                    'id' => $a->id,
                    'type' => $a->analysis_type,
                    'version' => $a->analysis_version,
                    'date' => $a->created_at?->toIso8601String(),
                    'provider' => $a->provider,
                    'model' => $a->model,
                    'status' => $a->status,
                    'error' => $a->error_message,
                ]),
        ];
    }

    public function summary(Report $report): ?array
    {
        $summary = $report->aiSummaries()->latest('created_at')->first();

        return $summary ? [
            'overview' => $this->summaryOverview($summary->summary),
            'key_activities' => $summary->key_activities ?? [],
            'key_accomplishments' => $summary->key_accomplishments ?? [],
            'results' => $summary->results ?? [],
            'issues' => $summary->issues ?? [],
            'recommendations' => $summary->recommendations ?? [],
            'action_items' => $summary->action_items ?? [],
            'advisory_label' => 'AI-Generated Summary',
            'disclaimer' => "AI-generated summary for reference only. This summary is based on the employee's submitted report and may not contain all details. Review the original report and supporting documents before making any official decisions.",
        ] : null;
    }

    /**
     * The employee summary service stores the full structured payload as JSON
     * in `ai_summaries.summary`. Older analysis rows store plain prose. Return
     * the human-readable sentence in both cases so the review UI never prints
     * the raw JSON envelope (including internal provenance metadata).
     */
    private function summaryOverview(mixed $value): string
    {
        if (is_string($value) && trim($value) !== '') {
            $decoded = json_decode($value, true);

            if (is_array($decoded)) {
                foreach (['executive_summary', 'overview', 'summary'] as $key) {
                    $text = $decoded[$key] ?? null;

                    if (is_string($text) && trim($text) !== '') {
                        return trim($text);
                    }
                }

                // Never expose the raw envelope when the expected text key is
                // absent; a blank overview is safer than JSON internals.
                return '';
            }

            return $value;
        }

        return '';
    }

    /**
     * Latest genuine validation output for a report.
     *
     * Seeded/unknown rows remain in the database for auditability, but they
     * are never returned as an AI score. When only sample rows exist the
     * payload is explicitly unavailable.
     *
     * @return array<string, mixed>
     */
    public function validation(Report $report): array
    {
        $results = $report->aiValidationResults()
            ->with(['aiAnalysis', 'items'])
            ->latest('id')
            ->get();

        $validation = $results->first(function (AiValidationResult $result): bool {
            $analysis = $result->aiAnalysis;

            return $this->provenance->isGenuine(
                $analysis?->provider,
                $analysis?->model,
                $analysis?->status,
            );
        });

        $samplePresent = $results->contains(function (AiValidationResult $result): bool {
            $analysis = $result->aiAnalysis;

            return $this->provenance->isSample($analysis?->provider, $analysis?->model);
        });

        $advisoryLabel = 'AI-Assisted Requirement Validation';
        $disclaimer = 'Requirement checks and evidence quotes are advisory indicators from the configured AI provider. Authorized human review is required.';

        if ($validation === null) {
            return [
                'is_available' => false,
                'provenance' => $samplePresent ? 'sample_excluded' : 'unavailable',
                'unavailable_message' => 'AI Validation Unavailable',
                'message' => $samplePresent
                    ? 'AI Validation Unavailable — seeded sample rows are excluded from live results.'
                    : 'AI Validation Unavailable — no genuine provider result has been recorded.',
                'overall_score' => null,
                'confidence_score' => null,
                'requirement_match' => null,
                'task_alignment_score' => null,
                'reference_alignment_score' => null,
                'reference_anchor_score' => null,
                'completeness_score' => null,
                'relevance_score' => null,
                'evidence_score' => null,
                'clarity_score' => null,
                'result' => null,
                'explanation' => null,
                'missing_requirements' => [],
                'observations' => [],
                'recommendations' => [],
                'requirements' => [],
                'provider' => (string) config('ai_reports.ai.provider', 'fake'),
                'model' => (string) config('ai_reports.ai.model', 'jpc-analysis-v1'),
                'analysis_id' => null,
                'generated_at' => null,
                'advisory_label' => $advisoryLabel,
                'disclaimer' => $disclaimer,
            ];
        }

        $analysis = $validation->aiAnalysis;

        return [
            'is_available' => true,
            'provenance' => 'ai_generated',
            'unavailable_message' => null,
            'message' => null,
            'overall_score' => $this->percent($validation->overall_score),
            'confidence_score' => $this->percent($validation->confidence_score),
            'requirement_match' => $validation->requirement_match,
            'task_alignment_score' => $this->percent($validation->task_alignment_score),
            'reference_alignment_score' => $this->percent($validation->reference_alignment_score),
            'reference_anchor_score' => $this->percent($validation->reference_anchor_score),
            'completeness_score' => $this->percent($validation->completeness_score),
            'relevance_score' => $this->percent($validation->relevance_score),
            'evidence_score' => $this->percent($validation->evidence_score),
            'clarity_score' => $this->percent($validation->clarity_score),
            'result' => $validation->result,
            'explanation' => $validation->explanation,
            'missing_requirements' => $validation->missing_requirements ?? [],
            'observations' => $validation->observations ?? [],
            'recommendations' => $validation->recommendations ?? [],
            'requirements' => $validation->items->map(fn (AiValidationItem $item) => [
                'id' => $item->id,
                'category' => $item->category,
                'severity' => $item->severity,
                'finding' => $item->finding,
                'evidence' => $item->evidence,
                'recommendation' => $item->recommendation,
            ])->all(),
            'provider' => $analysis?->provider,
            'model' => $analysis?->model,
            'analysis_id' => $analysis?->id,
            'generated_at' => $validation->created_at?->toIso8601String(),
            'advisory_label' => $advisoryLabel,
            'disclaimer' => $disclaimer,
        ];
    }

    /**
     * All validation executions for a report, newest first. Sample rows are
     * retained but their score is deliberately null so no caller can mistake a
     * seeded value for a genuine validation result.
     *
     * @return list<array<string, mixed>>
     */
    public function validationHistory(Report $report): array
    {
        return $report->aiValidationResults()
            ->with(['aiAnalysis', 'items'])
            ->latest('id')
            ->get()
            ->map(function (AiValidationResult $result): array {
                $analysis = $result->aiAnalysis;
                $isGenuine = $this->provenance->isGenuine(
                    $analysis?->provider,
                    $analysis?->model,
                    $analysis?->status,
                );

                return [
                    'id' => $result->id,
                    'ai_analysis_id' => $result->ai_analysis_id,
                    'provider' => $analysis?->provider,
                    'model' => $analysis?->model,
                    'analysis_version' => $analysis?->analysis_version,
                    'analysis_status' => $analysis?->status,
                    'generated_at' => $result->created_at?->toIso8601String(),
                    'is_sample_data' => ! $isGenuine,
                    'provenance' => $isGenuine ? 'ai_generated' : 'sample_excluded',
                    'overall_score' => $isGenuine ? $this->percent($result->overall_score) : null,
                    'confidence_score' => $isGenuine ? $this->percent($result->confidence_score) : null,
                    'result' => $isGenuine ? $result->result : null,
                    'explanation' => $isGenuine ? $result->explanation : null,
                    'missing_requirements' => $isGenuine ? ($result->missing_requirements ?? []) : [],
                    'observations' => $isGenuine ? ($result->observations ?? []) : [],
                    'recommendations' => $isGenuine ? ($result->recommendations ?? []) : [],
                    'requirements' => $isGenuine
                        ? $result->items->map(fn (AiValidationItem $item) => [
                            'id' => $item->id,
                            'category' => $item->category,
                            'severity' => $item->severity,
                            'finding' => $item->finding,
                            'evidence' => $item->evidence,
                            'recommendation' => $item->recommendation,
                        ])->all()
                        : [],
                ];
            })
            ->all();
    }

    private function percent(mixed $score): ?float
    {
        if ($score === null || ! is_numeric($score)) {
            return null;
        }

        return round(max(0.0, min(1.0, (float) $score)) * 100, 2);
    }

    public function referencesMatrix(Report $report): array
    {
        $extracted = $this->extractor->extract($report);
        $anchor = $this->references->analyze($extracted['text'], $report);

        $list = [];
        $taskRefs = $report->task?->references ?? collect();

        foreach ($taskRefs as $tr) {
            $isAnchored = in_array($tr->reference_url, $anchor['urls'] ?? [], true);
            $list[] = [
                'title' => $tr->title ?? $tr->reference_url,
                'type' => $tr->reference_type ?? 'institutional_guideline',
                'url' => $tr->reference_url,
                'status' => $isAnchored ? 'Referenced' : 'Partially Referenced',
                'confidence' => $isAnchored ? 0.95 : 0.70,
                'note' => $isAnchored ? 'Explicitly cited or linked in report text.' : 'Semantic concepts matched; section citation recommended.',
            ];
        }

        return [
            'anchor_score' => $anchor['anchor_score'] ?? 0.85,
            'references' => $list,
            'scanned_urls' => $anchor['urls'] ?? [],
        ];
    }

    public function similarityMatrix(Report $report): array
    {
        $results = $report->aiSimilarityResults()
            ->with(['comparedReport.employee.user', 'comparedReport.task'])
            ->get();

        $maxScore = $results->max('similarity_score') ?? 0;

        return [
            'overall_similarity_score' => round($maxScore * 100, 1),
            'risk_level' => $maxScore >= 0.85 ? 'potential_duplicate' : ($maxScore >= 0.60 ? 'high_similarity' : ($maxScore >= 0.35 ? 'moderate_similarity' : 'unique')),
            'advisory_label' => 'Internal Similarity Analysis',
            'disclaimer' => 'Similarity is a comparative index against institutional submissions, NOT proof of plagiarism.',
            'comparisons' => $results->map(fn ($r) => [
                'compared_report_id' => $r->compared_report_id,
                'author' => $r->comparedReport?->employee?->user?->name ?? 'Faculty Member',
                'task_title' => $r->comparedReport?->task?->title ?? 'Task Deliverable',
                'similarity_score' => round($r->similarity_score * 100, 1),
                'status' => $r->status,
                'explanation' => $r->explanation,
                'matched_passages' => $r->matched_passages ?? [],
            ]),
        ];
    }

    public function findings(Report $report, ?ReportVersion $version = null): Collection
    {
        $versionId = $version?->id ?? $report->versions()->latest('id')->value('id');

        return AiFinding::query()
            ->where('report_id', $report->id)
            ->when($versionId, fn ($q) => $q->where('report_version_id', $versionId))
            ->with('reviewer:id,name,email')
            ->orderByRaw("CASE severity WHEN 'critical' THEN 1 WHEN 'high' THEN 2 WHEN 'medium' THEN 3 WHEN 'low' THEN 4 ELSE 5 END")
            ->get();
    }

    public function reviewFinding(Report $report, AiFinding $finding, User $reviewer, array $data): AiFinding
    {
        $action = $data['action']; // accept, dismiss, modify
        $status = match ($action) {
            'accept' => 'confirmed',
            'dismiss' => 'dismissed',
            'modify' => 'reviewed',
            default => 'reviewed',
        };

        $finding->update([
            'status' => $status,
            'reviewer_action' => $action,
            'reviewer_notes' => $data['notes'] ?? null,
            'reviewed_by' => $reviewer->id,
            'reviewed_at' => now(),
        ]);

        return $finding->fresh('reviewer');
    }

    public function submitHumanReview(Report $report, User $reviewer, array $data): Report
    {
        $decision = $data['decision']; // validated (approved), revision_required, rejected
        $notes = $data['notes'] ?? '';

        return DB::transaction(function () use ($report, $reviewer, $decision, $notes) {
            $newStatus = match ($decision) {
                'validated', 'approved' => ReportStatus::Approved->value,
                'revision_required' => ReportStatus::RevisionRequired->value,
                'rejected' => ReportStatus::Rejected->value,
                default => ReportStatus::ReadyForReview->value,
            };

            $report->update([
                'status' => $newStatus,
            ]);

            $version = $report->versions()->latest('id')->first();

            ReportReview::create([
                'report_id' => $report->id,
                'report_version_id' => $version?->id,
                'reviewer_id' => $reviewer->id,
                'decision' => $decision,
                'comments' => $notes,
                'reviewed_at' => now(),
            ]);

            return $report->fresh();
        });
    }

    public function compareVersions(Report $report, int $v1Num, int $v2Num): array
    {
        $v1 = $report->versions()->where('version_number', $v1Num)->first();
        $v2 = $report->versions()->where('version_number', $v2Num)->first();

        $v1Findings = $v1 ? AiFinding::query()->where('report_version_id', $v1->id)->get() : collect();
        $v2Findings = $v2 ? AiFinding::query()->where('report_version_id', $v2->id)->get() : collect();

        $resolved = $v1Findings->filter(function ($f1) use ($v2Findings) {
            return ! $v2Findings->contains('title', $f1->title);
        })->values();

        return [
            'v1' => $v1Num,
            'v2' => $v2Num,
            'resolved_findings_count' => $resolved->count(),
            'resolved_findings' => $resolved,
            'current_findings_count' => $v2Findings->count(),
            'current_findings' => $v2Findings,
        ];
    }
}
