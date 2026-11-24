<?php

namespace App\Services\Admin;

use App\Models\Department;
use App\Models\Report;
use App\Models\TaskAssignment;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Chart-ready aggregates for the admin "Performance Overview" section.
 *
 * Every series is produced by a grouped SQL query — the frontend receives
 * plain arrays and renders them with the shared chart components, so no
 * number displayed on a chart is computed in the browser.
 *
 * Metric definitions (documented so the UI tooltips stay truthful):
 *  - task_completion_pct   = completed assignments / total assignments
 *  - report_coverage_pct   = distinct tasks carrying at least one report
 *                            / total tasks in the department
 *  - kpi_achievement_pct   = avg(employee_performance_records
 *                            .target_achievement_rate) for the department
 *  - ai_validation_score   = avg(ai_validation_results.overall_score) * 100
 *                            (stored as a 0..1 fraction, clamped to 0..100)
 *                            using only analyses from a verified live provider
 *                            (sample/fake/stub output excluded). Null when the
 *                            department has no verified score.
 */
class AdminPerformanceOverviewService
{
    /**
     * Sections A + B + C + D in a single payload so the dashboard renders in
     * one pass.
     *
     * @return array<string, mixed>
     */
    public function overview(?int $year = null, ?int $departmentId = null): array
    {
        $year ??= (int) now()->year;

        return [
            'year' => $year,
            'employee_progress' => $this->employeeProgress($departmentId),
            'department_performance' => $this->departmentPerformance($departmentId),
            'monthly_progress' => $this->monthlyProgress($year, $departmentId),
            'report_status' => $this->reportStatus($year, $departmentId),
            'generated_at' => now()->toIso8601String(),
        ];
    }

    /**
     * Section A — Overall Employee Progress (completed / in progress /
     * pending / late) as counts plus a percentage split.
     *
     * @return array<string, mixed>
     */
    public function employeeProgress(?int $departmentId = null): array
    {
        $base = TaskAssignment::query()
            ->when($departmentId !== null, fn (Builder $q) => $q->whereHas(
                'employee',
                fn (Builder $e) => $e->where('department_id', $departmentId),
            ));

        $row = (clone $base)
            ->selectRaw('count(*) as total')
            ->selectRaw('sum(case when status in ("completed","approved") then 1 else 0 end) as completed')
            ->selectRaw('sum(case when status in ("in_progress","submitted") then 1 else 0 end) as in_progress')
            ->selectRaw('sum(case when status in ("assigned","accepted","not_started") then 1 else 0 end) as pending')
            ->selectRaw('sum(case when status in ("completed","approved") and due_date is not null and completed_at is not null and completed_at > due_date then 1 else 0 end) as late')
            ->first();

        $total = (int) ($row->total ?? 0);

        return [
            'total' => $total,
            'items' => [
                ['key' => 'completed', 'label' => 'Completed', 'value' => (int) ($row->completed ?? 0), 'percent' => $this->percent((int) ($row->completed ?? 0), $total)],
                ['key' => 'in_progress', 'label' => 'In Progress', 'value' => (int) ($row->in_progress ?? 0), 'percent' => $this->percent((int) ($row->in_progress ?? 0), $total)],
                ['key' => 'pending', 'label' => 'Pending', 'value' => (int) ($row->pending ?? 0), 'percent' => $this->percent((int) ($row->pending ?? 0), $total)],
                ['key' => 'late', 'label' => 'Late', 'value' => (int) ($row->late ?? 0), 'percent' => $this->percent((int) ($row->late ?? 0), $total)],
            ],
        ];
    }

    /**
     * Section B — Department comparison across three independent measures.
     *
     * Deliberately NOT ranked: rows stay in alphabetical order so the UI can
     * show a neutral side-by-side comparison.
     *
     * @return list<array<string, mixed>>
     */
    public function departmentPerformance(?int $departmentId = null): array
    {
        $taskRows = DB::table('departments')
            ->leftJoin('employees', function ($join) {
                $join->on('employees.department_id', '=', 'departments.id')
                    ->whereNull('employees.deleted_at');
            })
            ->leftJoin('task_assignments', function ($join) {
                $join->on('task_assignments.employee_id', '=', 'employees.id')
                    ->whereNull('task_assignments.deleted_at');
            })
            ->whereNull('departments.deleted_at')
            ->when($departmentId !== null, fn ($q) => $q->where('departments.id', $departmentId))
            ->groupBy('departments.id', 'departments.name')
            ->select('departments.id', 'departments.name')
            ->selectRaw('count(task_assignments.id) as tasks_total')
            ->selectRaw('sum(case when task_assignments.status in ("completed","approved") then 1 else 0 end) as tasks_completed')
            ->selectRaw('sum(case when task_assignments.status not in ("completed","approved") and coalesce(task_assignments.due_date, (select tasks.due_date from tasks where tasks.id = task_assignments.task_id)) is not null and coalesce(task_assignments.due_date, (select tasks.due_date from tasks where tasks.id = task_assignments.task_id)) < CURRENT_DATE then 1 else 0 end) as tasks_overdue')
            ->get()
            ->keyBy('id');

        $reportRows = DB::table('departments')
            ->leftJoin('employees', function ($join) {
                $join->on('employees.department_id', '=', 'departments.id')
                    ->whereNull('employees.deleted_at');
            })
            ->leftJoin('task_assignments', function ($join) {
                $join->on('task_assignments.employee_id', '=', 'employees.id')
                    ->whereNull('task_assignments.deleted_at');
            })
            ->leftJoin('reports', function ($join) {
                $join->on('reports.task_id', '=', 'task_assignments.task_id')
                    ->whereNull('reports.deleted_at');
            })
            ->whereNull('departments.deleted_at')
            ->when($departmentId !== null, fn ($q) => $q->where('departments.id', $departmentId))
            ->groupBy('departments.id')
            ->select('departments.id')
            ->selectRaw('count(distinct case when reports.id is not null then task_assignments.task_id end) as tasks_with_reports')
            ->pluck('tasks_with_reports', 'id');

        $kpiRows = DB::table('employees')
            ->join('employee_performance_records', 'employee_performance_records.employee_id', '=', 'employees.id')
            ->whereNull('employees.deleted_at')
            ->when($departmentId !== null, fn ($q) => $q->where('employees.department_id', $departmentId))
            ->whereNotNull('employee_performance_records.target_achievement_rate')
            ->groupBy('employees.department_id')
            ->select('employees.department_id')
            ->selectRaw('avg(employee_performance_records.target_achievement_rate) as avg_achievement')
            ->pluck('avg_achievement', 'department_id');

        $aiRows = DB::table('ai_validation_results')
            ->join('reports', 'reports.id', '=', 'ai_validation_results.report_id')
            ->join('employees', 'employees.id', '=', 'reports.employee_id')
            ->join('ai_analyses', 'ai_analyses.id', '=', 'ai_validation_results.ai_analysis_id')
            ->whereNull('reports.deleted_at')
            ->whereNull('employees.deleted_at')
            ->when($departmentId !== null, fn ($q) => $q->where('employees.department_id', $departmentId))
            ->whereNotNull('ai_validation_results.overall_score')
            // Only verified live AI analysis counts toward this score. This
            // mirrors AdminInsightService::isLiveRun(): seeded/unknown
            // provenance (for example `jpc.sample`) is never presented as a
            // real analysis.
            ->whereNotNull('ai_analyses.provider')
            ->whereRaw("lower(trim(ai_analyses.provider)) not in ('', 'null')")
            ->whereRaw("lower(ai_analyses.provider) not like '%sample%'")
            ->whereRaw("lower(ai_analyses.provider) not like '%fake%'")
            ->whereRaw("lower(ai_analyses.provider) not like '%stub%'")
            ->whereRaw("lower(coalesce(ai_analyses.model, '')) not like '%sample%'")
            ->whereRaw("lower(coalesce(ai_analyses.model, '')) not like '%development%'")
            ->groupBy('employees.department_id')
            ->select('employees.department_id')
            ->selectRaw('avg(ai_validation_results.overall_score) as avg_score')
            ->pluck('avg_score', 'department_id');

        return Department::query()
            ->when($departmentId !== null, fn (Builder $q) => $q->where('id', $departmentId))
            ->orderBy('name')
            ->get(['id', 'name'])
            ->map(function (Department $department) use ($taskRows, $reportRows, $kpiRows, $aiRows) {
                $id = $department->id;
                $taskRow = $taskRows->get($id);
                $tasksTotal = (int) ($taskRow->tasks_total ?? 0);
                $tasksCompleted = (int) ($taskRow->tasks_completed ?? 0);
                $withReports = (int) ($reportRows->get($id) ?? 0);
                $kpi = $kpiRows->get($id);
                $ai = $aiRows->get($id);

                return [
                    'id' => $id,
                    'name' => $department->name,
                    'task_completion_pct' => $this->percent($tasksCompleted, $tasksTotal),
                    'report_coverage_pct' => $this->percent($withReports, $tasksTotal),
                    'kpi_achievement_pct' => $kpi === null ? null : round((float) $kpi, 2),
                    'ai_validation_score' => $ai === null
                        ? null
                        : round(max(0.0, min(1.0, (float) $ai)) * 100, 2),
                    'late_tasks' => (int) ($taskRow->tasks_overdue ?? 0),
                    'tasks_total' => $tasksTotal,
                ];
            })
            ->all();
    }

    /**
     * Section C — Monthly progress for January..December of the given year.
     *
     * All twelve months are always returned (zero-filled) so the chart keeps a
     * stable x-axis instead of collapsing the months that have no data.
     *
     * @return list<array<string, mixed>>
     */
    public function monthlyProgress(int $year, ?int $departmentId = null): array
    {
        $isSqlite = DB::connection()->getDriverName() === 'sqlite';
        $assignedMonthExpr = $isSqlite ? "CAST(strftime('%m', assigned_at) AS INTEGER)" : 'month(assigned_at)';
        $submittedMonthExpr = $isSqlite ? "CAST(strftime('%m', submitted_at) AS INTEGER)" : 'month(submitted_at)';

        $assignmentRows = TaskAssignment::query()
            ->when($departmentId !== null, fn (Builder $q) => $q->whereHas(
                'employee',
                fn (Builder $e) => $e->where('department_id', $departmentId),
            ))
            ->whereYear('assigned_at', $year)
            ->selectRaw("{$assignedMonthExpr} as month")
            ->selectRaw('count(*) as total')
            ->selectRaw('sum(case when status in ("completed","approved") then 1 else 0 end) as completed')
            ->selectRaw('sum(case when status in ("completed","approved") and due_date is not null and completed_at is not null and completed_at > due_date then 1 else 0 end) as late')
            ->groupBy('month')
            ->get()
            ->keyBy('month');

        $reportRows = Report::query()
            ->when($departmentId !== null, fn (Builder $q) => $q->whereHas(
                'employee',
                fn (Builder $e) => $e->where('department_id', $departmentId),
            ))
            ->whereYear('submitted_at', $year)
            ->selectRaw("{$submittedMonthExpr} as month")
            ->selectRaw('count(*) as reports')
            ->groupBy('month')
            ->pluck('reports', 'month');

        $months = [];
        for ($month = 1; $month <= 12; $month++) {
            $row = $assignmentRows->get($month);
            $total = (int) ($row->total ?? 0);
            $completed = (int) ($row->completed ?? 0);

            $months[] = [
                'month' => $month,
                'label' => Carbon::create($year, $month, 1)->format('M'),
                'key' => sprintf('%d-%02d', $year, $month),
                'total' => $total,
                'completed' => $completed,
                'late' => (int) ($row->late ?? 0),
                'reports' => (int) ($reportRows->get($month) ?? 0),
                'completion_rate' => $this->percent($completed, $total),
            ];
        }

        return $months;
    }

    /**
     * Section D — Report status split.
     *
     * The donut categories are mutually exclusive workflow states: every
     * report contributes to exactly one bucket, so the slice values always sum
     * to `total`. Lateness is a timing attribute, not a workflow status, and is
     * returned separately as `late`.
     *
     * @return array<string, mixed>
     */
    public function reportStatus(?int $year = null, ?int $departmentId = null): array
    {
        $year ??= (int) now()->year;

        $base = Report::query()
            ->when($departmentId !== null, fn (Builder $q) => $q->whereHas(
                'employee',
                fn (Builder $e) => $e->where('department_id', $departmentId),
            ))
            // Period selection: submitted reports are counted in their
            // submission year; reports that were never submitted (for example
            // drafts) are counted in the year they were created.
            ->where(function (Builder $q) use ($year) {
                $q->whereYear('submitted_at', $year)
                    ->orWhere(fn (Builder $q) => $q->whereNull('submitted_at')->whereYear('created_at', $year));
            });

        $counts = (clone $base)
            ->selectRaw('status, count(*) as aggregate')
            ->groupBy('status')
            ->pluck('aggregate', 'status');

        // Explicit exclusive workflow groups. Unknown statuses fall into
        // "Other" so the buckets still cover every report exactly once.
        $groups = [
            ['key' => 'approved', 'label' => 'Approved', 'statuses' => ['approved']],
            ['key' => 'pending_review', 'label' => 'Pending Review', 'statuses' => ['submitted', 'processing', 'resubmitted', 'under_review']],
            ['key' => 'revision_required', 'label' => 'Revision Required', 'statuses' => ['revision_required']],
            ['key' => 'draft', 'label' => 'Draft', 'statuses' => ['draft']],
            ['key' => 'rejected', 'label' => 'Rejected', 'statuses' => ['rejected']],
            ['key' => 'cancelled', 'label' => 'Cancelled', 'statuses' => ['cancelled']],
            ['key' => 'archived', 'label' => 'Archived', 'statuses' => ['archived']],
        ];

        $statusGroup = [];
        foreach ($groups as $group) {
            foreach ($group['statuses'] as $status) {
                $statusGroup[$status] = $group['key'];
            }
        }

        $values = array_fill_keys(array_column($groups, 'key'), 0);
        $other = 0;

        foreach ($counts as $status => $count) {
            $key = $statusGroup[$status] ?? null;

            if ($key === null) {
                $other += (int) $count;
            } else {
                $values[$key] += (int) $count;
            }
        }

        $total = array_sum($values) + $other;
        $late = (clone $base)->where('is_late', true)->count();

        $items = [];
        foreach ($groups as $group) {
            $value = $values[$group['key']];
            $items[] = [
                'key' => $group['key'],
                'label' => $group['label'],
                'value' => $value,
                'percent' => $this->percent($value, $total),
            ];
        }

        $items[] = [
            'key' => 'other',
            'label' => 'Other',
            'value' => $other,
            'percent' => $this->percent($other, $total),
        ];

        return [
            'total' => $total,
            'late' => $late,
            'late_percent' => $this->percent($late, $total),
            'items' => $items,
        ];
    }

    private function percent(int $part, int $whole): float
    {
        return $whole > 0 ? round(($part / $whole) * 100, 2) : 0.0;
    }
}
