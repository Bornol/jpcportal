<?php

namespace App\Services\Performance;

use App\Enums\ReportStatus;
use App\Models\Employee;
use App\Models\EmployeeTarget;
use App\Models\Report;
use App\Models\TaskAssignment;
use App\Models\TaskSubmission;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

class KpiCalculationService
{
    /**
     * Task assignments only reach this state after reviewer approval.
     * `progress_percentage = 100` alone is not proof of completion.
     */
    private const COMPLETED_TASK_STATUSES = ['completed', 'approved'];

    /**
     * Calculate Task Completion Rate.
     * Formula: Completed Tasks / Assigned Tasks * 100
     *
     * @return array{rate: float, completed: int, total: int}
     */
    public function calculateTaskCompletionRate(Employee $employee, Carbon $start, Carbon $end): array
    {
        $assignments = $this->periodAssignments($employee, $start, $end);

        $total = $assignments->count();
        $completed = $assignments->whereIn('status', self::COMPLETED_TASK_STATUSES)->count();

        return [
            'rate' => $this->rate($completed, $total),
            'completed' => $completed,
            'total' => $total,
        ];
    }

    /**
     * Calculate Report Completion Rate.
     * Formula: Valid Submitted Reports / Expected Reports * 100
     *
     * @return array{rate: float, completed: int, expected: int}
     */
    public function calculateReportCompletionRate(Employee $employee, Carbon $start, Carbon $end, int $expectedFallback = 0): array
    {
        // Expected reports follow the existing rule: the tasks assigned in the
        // period define how many reports can be expected.
        $taskCount = $this->periodAssignments($employee, $start, $end)->count();
        $expected = $taskCount > 0 ? $taskCount : $expectedFallback;

        // A valid submission is a real report with a submission timestamp.
        // Drafts and cancelled rows are not submissions; archived rows remain
        // valid historical submissions.
        $reports = Report::query()
            ->where('employee_id', $employee->id)
            ->whereNotNull('submitted_at')
            ->whereBetween('submitted_at', [$start, $end])
            ->whereNotIn('status', [ReportStatus::Draft->value, ReportStatus::Cancelled->value])
            ->get(['id', 'task_id']);

        $completed = $reports->unique('id')->count();

        // If expected is 0 but we have reports submitted, expected is at least completed.
        if ($expected === 0 && $completed > 0) {
            $expected = $completed;
        }

        return [
            'rate' => $this->rate($completed, $expected),
            'completed' => $completed,
            'expected' => $expected,
        ];
    }

    /**
     * Calculate On-Time Submission Rate.
     * Formula: On-Time Submissions / Submitted Items * 100
     *
     * Uses real timestamps against the effective deadline (report deadline,
     * assignment due date, then task due date). Task submissions and reports
     * are unified by task so the same deliverable is never counted twice.
     *
     * @return array{rate: float, on_time: int, submitted: int, late: int}
     */
    public function calculateOnTimeRate(Employee $employee, Carbon $start, Carbon $end): array
    {
        /** @var array<string, array{at: Carbon, deadline: Carbon|null}> $events */
        $events = [];

        // Reports are the official submission record when one exists.
        $reports = Report::query()
            ->where('employee_id', $employee->id)
            ->whereNotNull('submitted_at')
            ->whereBetween('submitted_at', [$start, $end])
            ->whereNotIn('status', [ReportStatus::Draft->value, ReportStatus::Cancelled->value])
            ->with('task:id,due_date')
            ->get();

        foreach ($reports as $report) {
            $deadline = $report->deadline ?? $report->task?->due_date;
            $key = $report->task_id !== null ? 'task:'.$report->task_id : 'report:'.$report->id;
            $events[$key] ??= [
                'at' => $report->submitted_at,
                'deadline' => $deadline instanceof Carbon ? $deadline->copy() : null,
            ];
        }

        // Task submissions cover work that is submitted without a formal report.
        // Only the latest version per assignment is considered.
        $submissions = TaskSubmission::query()
            ->whereIn('task_assignment_id', TaskAssignment::query()
                ->where('employee_id', $employee->id)
                ->select('id'))
            ->whereNotNull('submitted_at')
            ->whereBetween('submitted_at', [$start, $end])
            ->with(['assignment:id,employee_id,task_id,due_date', 'assignment.task:id,due_date'])
            ->orderByDesc('version')
            ->orderByDesc('id')
            ->get()
            ->unique('task_assignment_id');

        foreach ($submissions as $submission) {
            $assignment = $submission->assignment;

            if ($assignment === null) {
                continue;
            }

            $key = $assignment->task_id !== null ? 'task:'.$assignment->task_id : 'assignment:'.$assignment->id;
            $deadline = $assignment->due_date ?? $assignment->task?->due_date;

            $events[$key] ??= [
                'at' => $submission->submitted_at,
                'deadline' => $deadline instanceof Carbon ? $deadline->copy() : null,
            ];
        }

        $submitted = count($events);
        if ($submitted === 0) {
            return [
                'rate' => 0.00,
                'on_time' => 0,
                'submitted' => 0,
                'late' => 0,
            ];
        }

        $onTime = 0;
        foreach ($events as $event) {
            if ($event['deadline'] === null || $event['at']->lte($event['deadline']->copy()->endOfDay())) {
                $onTime++;
            }
        }

        $late = $submitted - $onTime;

        return [
            'rate' => $this->rate($onTime, $submitted),
            'on_time' => $onTime,
            'submitted' => $submitted,
            'late' => $late,
        ];
    }

    /**
     * Calculate Approval Rate.
     * Formula: Approved Reports / Reviewed Reports * 100
     *
     * Only approved reports count as approved; rejected and still-pending rows
     * are never treated as approvals. Duplicate approval rows for one report
     * are collapsed by report id.
     *
     * @return array{rate: float, approved: int, reviewed: int, rejected: int}
     */
    public function calculateApprovalRate(Employee $employee, Carbon $start, Carbon $end): array
    {
        $reports = Report::query()
            ->where('employee_id', $employee->id)
            ->whereIn('status', [ReportStatus::Approved->value, ReportStatus::Rejected->value])
            ->where(function (Builder $q) use ($start, $end) {
                $q->whereBetween('approved_at', [$start, $end])
                    ->orWhereBetween('rejected_at', [$start, $end])
                    ->orWhereHas('approvals', fn (Builder $approval) => $approval->whereBetween('approved_at', [$start, $end]));
            })
            ->with(['approvals:id,report_id,decision,approved_at'])
            ->get()
            ->unique('id');

        $reviewed = $reports->count();
        if ($reviewed === 0) {
            return [
                'rate' => 0.00,
                'approved' => 0,
                'reviewed' => 0,
                'rejected' => 0,
            ];
        }

        $approved = $reports->filter(function (Report $report): bool {
            $status = $report->status instanceof ReportStatus
                ? $report->status->value
                : (string) $report->status;

            if ($status !== ReportStatus::Approved->value) {
                return false;
            }

            // Prefer a real approval record; fall back to the approval
            // timestamp used by the existing workflow.
            $hasApprovalRecord = $report->approvals->contains(
                fn ($approval) => strtolower((string) ($approval->decision ?? 'approved')) === 'approved'
            );

            return $hasApprovalRecord || $report->approved_at !== null;
        })->count();

        $rejected = $reviewed - $approved;

        return [
            'rate' => $this->rate($approved, $reviewed),
            'approved' => $approved,
            'reviewed' => $reviewed,
            'rejected' => $rejected,
        ];
    }

    /**
     * Calculate Target Achievement Rate.
     * Formula: Weighted achieved target value / weighted target value * 100
     *
     * Mirrors the canonical target-progress rule used by the employee target
     * workspace: sub-target progress when present, else the share of linked
     * tasks that reached completed, else the stored completed state. A
     * completed task is never assumed to complete an independent KPI.
     *
     * @return array{rate: float, achieved: float, target: float}
     */
    public function calculateTargetAchievementRate(Employee $employee, Carbon $start, Carbon $end): array
    {
        $targets = EmployeeTarget::query()
            ->where('employee_id', $employee->id)
            ->where(function (Builder $q) use ($start, $end) {
                $q->whereBetween('created_at', [$start, $end])
                    ->orWhere(function (Builder $sub) use ($start, $end) {
                        $sub->whereNotNull('start_date')
                            ->where('start_date', '<=', $end->toDateString())
                            ->where(function (Builder $sub2) use ($start) {
                                $sub2->whereNull('end_date')
                                    ->orWhere('end_date', '>=', $start->toDateString());
                            });
                    })
                    ->orWhereHas('annualPlan.academicYear', function (Builder $ay) use ($start, $end) {
                        $ay->where('start_date', '<=', $end->toDateString())
                            ->where('end_date', '>=', $start->toDateString());
                    });
            })
            ->with([
                'breakdowns:id,employee_target_id,progress,target_value',
                'tasks:id,employee_target_id,status',
            ])
            ->get();

        if ($targets->isEmpty()) {
            return [
                'rate' => 0.00,
                'achieved' => 0.00,
                'target' => 0.00,
            ];
        }

        $totalTarget = 0.00;
        $totalAchieved = 0.00;

        foreach ($targets as $target) {
            $targetVal = (float) ($target->target_value ?? 100.00);
            $progress = $this->targetProgress($target);

            $totalTarget += $targetVal;
            $totalAchieved += $targetVal * (max(0.0, min(100.0, $progress)) / 100);
        }

        return [
            'rate' => $this->rate($totalAchieved, $totalTarget),
            'achieved' => round($totalAchieved, 2),
            'target' => round($totalTarget, 2),
        ];
    }

    /**
     * Assignments that belong to the requested period.
     *
     * A task is relevant when it was assigned, due, or completed inside the
     * window. The same task is never counted twice within one period.
     *
     * @return Collection<int, TaskAssignment>
     */
    private function periodAssignments(Employee $employee, Carbon $start, Carbon $end): Collection
    {
        return TaskAssignment::query()
            ->where('employee_id', $employee->id)
            ->where('status', '!=', 'cancelled')
            ->where(function (Builder $q) use ($start, $end) {
                $q->whereBetween('assigned_at', [$start, $end])
                    ->orWhereBetween('created_at', [$start, $end])
                    ->orWhereBetween('due_date', [$start, $end])
                    ->orWhereBetween('completed_at', [$start, $end])
                    ->orWhereHas('task', function (Builder $task) use ($start, $end) {
                        $task->whereBetween('due_date', [$start, $end]);
                    });
            })
            ->orderByDesc('id')
            ->get()
            ->unique('task_id')
            ->values();
    }

    /**
     * Target progress percentage from real evidence.
     */
    private function targetProgress(EmployeeTarget $target): float
    {
        $breakdowns = $target->breakdowns;

        if ($breakdowns->isNotEmpty()) {
            $weight = (float) $breakdowns->sum(fn ($breakdown) => (float) ($breakdown->target_value ?? 1));
            $weighted = (float) $breakdowns->sum(
                fn ($breakdown) => (float) ($breakdown->target_value ?? 1) * (float) $breakdown->progress
            );

            return $weight > 0 ? round($weighted / $weight, 2) : 0.00;
        }

        $tasks = $target->tasks;
        if ($tasks->isNotEmpty()) {
            $completed = $tasks->where('status', 'completed')->count();

            return round(($completed / $tasks->count()) * 100, 2);
        }

        $stored = strtolower((string) $target->status);

        return in_array($stored, ['achieved', 'completed', 'approved'], true) ? 100.00 : 0.00;
    }

    /**
     * Safe percentage calculation — zero denominators never divide by zero.
     */
    private function rate(float|int $numerator, float|int $denominator): float
    {
        if ($denominator <= 0) {
            return 0.00;
        }

        return round(min(100.0, max(0.0, ($numerator / $denominator) * 100)), 2);
    }
}
