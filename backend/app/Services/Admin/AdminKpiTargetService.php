<?php

namespace App\Services\Admin;

use App\Models\AcademicYear;
use App\Models\AnnualPlan;
use App\Models\Department;
use App\Models\DepartmentHead;
use App\Models\EmployeeTarget;
use App\Models\User;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;

/**
 * Admin "KPI & Targets" data source.
 *
 * IMPORTANT — how "actual" and "achievement" are derived:
 * `employee_targets` has NO `actual_value` column (only `target_value`), so
 * this service never fabricates one. The real, countable actual for a target
 * is the number of its linked tasks that reached a completed state, and
 * achievement is that completed count over the total linked task count.
 * When a target has no linked tasks the achievement is reported as null
 * rather than 0, so the UI can distinguish "no data" from "zero achieved".
 *
 * Derived status is reported alongside the stored status because the stored
 * value is only ever draft/active/completed and cannot express "missed".
 */
class AdminKpiTargetService
{
    public const STATUS_COMPLETED = 'completed';

    public const STATUS_IN_PROGRESS = 'in_progress';

    public const STATUS_MISSED = 'missed';

    public const STATUS_NOT_STARTED = 'not_started';

    public const STATUS_ACTIVE = 'active';

    public const STATUS_DRAFT = 'draft';

    /**
     * Aggregate counters shown above the table.
     *
     * Every toolbar filter — including `status` — is applied here, so the
     * cards, donut and table always describe the same result set. When a
     * single status is selected the matching card shows the filtered total and
     * the other buckets read zero.
     *
     * @param  array<string, mixed>  $filters
     * @return array<string, mixed>
     */
    public function summary(array $filters): array
    {
        unset($filters['per_page'], $filters['page']);

        $rows = $this->buildQuery($filters)
            ->with([
                'employee.department:id,name',
                'tasks:id,employee_target_id,status',
                'annualPlan:id,academic_year_id',
                'annualPlan.academicYear:id,name',
            ])
            ->get()
            ->map(fn (EmployeeTarget $target) => $this->decorate($target));

        $completed = $rows->where('derived_status', self::STATUS_COMPLETED)->count();
        $inProgress = $rows->where('derived_status', self::STATUS_IN_PROGRESS)->count();
        $missed = $rows->where('derived_status', self::STATUS_MISSED)->count();

        return [
            'total_kpis' => $rows->count(),
            'completed_targets' => $completed,
            'in_progress_targets' => $inProgress,
            'missed_targets' => $missed,
            'not_started_targets' => $rows->where('derived_status', self::STATUS_NOT_STARTED)->count(),
            'avg_kpi_achievement' => $this->average($rows->pluck('achievement_pct')->filter(fn ($v) => $v !== null)),
        ];
    }

    /**
     * A single target in the decorated row shape, for show/edit endpoints.
     * Returns null when the id is unknown so the caller can answer 404.
     *
     * @return array<string, mixed>|null
     */
    public function detail(int $id): ?array
    {
        $target = EmployeeTarget::query()
            ->with([
                'employee:id,first_name,last_name,employee_number,department_id',
                'employee.department:id,name',
                'tasks:id,employee_target_id,status',
                'annualPlan:id,academic_year_id,department_id,title',
                'annualPlan.academicYear:id,name',
                'annualPlan.department:id,name',
            ])
            ->find($id);

        return $target ? $this->decorate($target) : null;
    }

    /**
     * Paginated KPI/target rows.
     *
     * @param  array<string, mixed>  $filters
     */
    public function paginate(array $filters): LengthAwarePaginator
    {
        $perPage = min((int) ($filters['per_page'] ?? 15), 100);

        return $this->buildQuery($filters)
            ->with([
                'employee:id,first_name,last_name,employee_number,department_id',
                'employee.department:id,name',
                'tasks:id,employee_target_id,status',
                'annualPlan:id,academic_year_id',
                'annualPlan.academicYear:id,name',
            ])
            ->orderByDesc('id')
            ->paginate($perPage)
            ->through(fn (EmployeeTarget $target) => $this->decorate($target));
    }

    /**
     * Paginated KPI/target rows for one department.
     *
     * The register row shape is shared with the Admin KPI Target Register so
     * Department Heads see the exact same Admin-created records; only the
     * department scope differs. The department filter is forced here and can
     * never be widened by a request parameter.
     *
     * @param  array<string, mixed>  $filters
     */
    public function paginateForDepartment(int $departmentId, array $filters = []): LengthAwarePaginator
    {
        $filters['department_id'] = $departmentId;
        $perPage = min((int) ($filters['per_page'] ?? 15), 100);

        return $this->buildQuery($filters)
            ->with([
                'employee:id,first_name,last_name,employee_number,department_id',
                'employee.department:id,name',
                'tasks:id,employee_target_id,status',
                'annualPlan:id,academic_year_id',
                'annualPlan.academicYear:id,name',
            ])
            ->orderByDesc('id')
            ->paginate($perPage)
            ->through(fn (EmployeeTarget $target) => $this->decorate($target));
    }

    /**
     * Summary cards for one department, using the same filters as the register.
     *
     * @param  array<string, mixed>  $filters
     * @return array<string, mixed>
     */
    public function summaryForDepartment(int $departmentId, array $filters = []): array
    {
        $filters['department_id'] = $departmentId;

        return $this->summary($filters);
    }

    /**
     * A single Admin-created target, only when it belongs to the department.
     *
     * @return array<string, mixed>|null
     */
    public function detailForDepartment(int $departmentId, int $id): ?array
    {
        $detail = $this->detail($id);

        if ($detail === null || (int) ($detail['department_id'] ?? 0) !== $departmentId) {
            return null;
        }

        return $detail;
    }

    /**
     * Filter options for the toolbar.
     *
     * @return array<string, mixed>
     */
    public function options(): array
    {
        return [
            'departments' => Department::query()->orderBy('name')->get(['id', 'name'])
                ->map(fn (Department $department) => ['id' => $department->id, 'name' => $department->name])->all(),
            'academic_years' => AcademicYear::query()->orderByDesc('start_date')->get(['id', 'name', 'status'])
                ->map(fn (AcademicYear $year) => ['id' => $year->id, 'name' => $year->name, 'status' => $year->status])->all(),
            // Current department-head assignments. `id` is the head's employee
            // id because an `employee_targets` row is anchored to an employee.
            'department_heads' => DepartmentHead::query()
                ->current()
                ->with([
                    'employee:id,first_name,middle_name,last_name,suffix,employee_number,department_id',
                    'department:id,name',
                ])
                ->get()
                ->filter(fn (DepartmentHead $head) => $head->employee !== null)
                ->map(fn (DepartmentHead $head) => [
                    'id' => $head->employee_id,
                    'employee_id' => $head->employee_id,
                    'name' => $head->employee->full_name,
                    'employee_number' => $head->employee->employee_number,
                    'department_id' => $head->department_id,
                    'department_name' => $head->department?->name,
                ])
                ->values()
                ->all(),
            'statuses' => [
                ['value' => self::STATUS_COMPLETED, 'label' => 'Completed'],
                ['value' => self::STATUS_IN_PROGRESS, 'label' => 'In Progress'],
                ['value' => self::STATUS_MISSED, 'label' => 'Missed'],
                ['value' => self::STATUS_NOT_STARTED, 'label' => 'Not Started'],
            ],
        ];
    }

    /**
     * Resolve the two foreign keys an `employee_targets` row requires from the
     * admin-facing form fields (department, academic year, responsible head).
     *
     * - The responsible head must be the current head of the selected
     *   department (validated against `department_heads`).
     * - The row is anchored to the department's annual plan for that academic
     *   year. If the department has no plan yet, one is created in the existing
     *   `annual_plans` table rather than duplicating planning structures.
     *
     * @param  array<string, mixed>  $data
     * @return array{annual_plan_id: int, employee_id: int}
     */
    public function resolveWriteContext(array $data, ?User $user, ?int $targetId = null): array
    {
        $departmentId = (int) $data['department_id'];
        $academicYearId = (int) $data['academic_year_id'];
        $headEmployeeId = (int) $data['department_head_id'];

        $isCurrentHead = DepartmentHead::query()
            ->current()
            ->where('department_id', $departmentId)
            ->where('employee_id', $headEmployeeId)
            ->exists();

        // Keep historical targets editable after a head change: an existing
        // row may still point at the previously responsible head.
        $isExistingResponsible = $targetId !== null
            && EmployeeTarget::query()
                ->whereKey($targetId)
                ->where('employee_id', $headEmployeeId)
                ->whereHas('employee', fn (Builder $employee) => $employee->where('department_id', $departmentId))
                ->exists();

        if (! $isCurrentHead && ! $isExistingResponsible) {
            throw ValidationException::withMessages([
                'department_head_id' => 'Select the current department head for the chosen department.',
            ]);
        }

        $plan = AnnualPlan::query()
            ->where('department_id', $departmentId)
            ->where('academic_year_id', $academicYearId)
            ->orderByDesc('id')
            ->first();

        if ($plan === null) {
            $department = Department::query()->findOrFail($departmentId);
            $academicYear = AcademicYear::query()->findOrFail($academicYearId);

            $plan = AnnualPlan::create([
                'academic_year_id' => $academicYear->id,
                'department_id' => $department->id,
                'title' => mb_substr($department->name.' — '.$academicYear->name.' Institutional KPI Plan', 0, 200),
                'description' => 'Created automatically when an institutional KPI target was defined for this department and academic year.',
                'status' => self::STATUS_DRAFT,
                'created_by' => $user?->id,
            ]);
        }

        return [
            'annual_plan_id' => (int) $plan->id,
            'employee_id' => $headEmployeeId,
        ];
    }

    /**
     * Base query with every toolbar filter applied.
     *
     * @param  array<string, mixed>  $filters
     */
    private function buildQuery(array $filters): Builder
    {
        $query = EmployeeTarget::query();

        if (! empty($filters['employee_id'])) {
            $query->where('employee_id', (int) $filters['employee_id']);
        }

        if (! empty($filters['department_id'])) {
            $query->whereHas('employee', fn (Builder $e) => $e->where('department_id', (int) $filters['department_id']));
        }

        if (! empty($filters['academic_year_id'])) {
            $query->whereHas('annualPlan', fn (Builder $p) => $p->where('academic_year_id', (int) $filters['academic_year_id']));
        }

        if (! empty($filters['from_date'])) {
            $query->whereDate('end_date', '>=', $filters['from_date']);
        }

        if (! empty($filters['to_date'])) {
            $query->whereDate('end_date', '<=', $filters['to_date']);
        }

        if (! empty($filters['search'])) {
            $term = '%'.str_replace(['%', '_'], ['\%', '\_'], (string) $filters['search']).'%';
            $query->where(function (Builder $inner) use ($term) {
                $inner->where('title', 'like', $term)->orWhere('description', 'like', $term);
            });
        }

        // The stored status can only be draft/active/completed. The richer
        // derived statuses depend on linked task completion, so they are
        // expressed with whereHas/whereDoesntHave to stay correct under
        // pagination (filtering after hydration would break page counts).
        //
        // Each branch below must mirror deriveStatus() exactly, otherwise the
        // table, summary cards and donut can disagree with the row badges.
        $status = $filters['status'] ?? null;

        if ($status === self::STATUS_DRAFT || $status === self::STATUS_ACTIVE) {
            $query->where('status', $status);
        } elseif ($status === self::STATUS_COMPLETED) {
            // Completed: stored-completed with no linked tasks, OR linked
            // tasks where every task has reached completed.
            $query->where(function (Builder $inner) {
                $inner->where(function (Builder $stored) {
                    $stored->where('status', self::STATUS_COMPLETED)
                        ->whereDoesntHave('tasks');
                })->orWhere(function (Builder $tasks) {
                    $tasks->whereHas('tasks')
                        ->whereDoesntHave('tasks', fn (Builder $t) => $this->notFinished($t));
                });
            });
        } elseif ($status === self::STATUS_NOT_STARTED) {
            // Not started: no task evidence and the stored status is not completed.
            $query->where('status', '!=', self::STATUS_COMPLETED)
                ->whereDoesntHave('tasks');
        } elseif ($status === self::STATUS_MISSED) {
            // Missed: unfinished linked work whose period end is before today.
            // The stored status must not override the task evidence.
            $query->whereHas('tasks', fn (Builder $t) => $this->notFinished($t))
                ->whereNotNull('end_date')
                ->whereDate('end_date', '<', now()->toDateString());
        } elseif ($status === self::STATUS_IN_PROGRESS) {
            // In progress: unfinished linked work whose period has not expired.
            // end_date is inclusive, so a target ending today is still in progress.
            $query->whereHas('tasks', fn (Builder $t) => $this->notFinished($t))
                ->where(function (Builder $window) {
                    $window->whereNull('end_date')
                        ->orWhereDate('end_date', '>=', now()->toDateString());
                });
        }

        return $query;
    }

    /**
     * Constrain a task relation to work that is not yet finished.
     *
     * `tasks` has no `approved` state — a task is finished only once its status
     * is `completed` (see App\Models\Task::scopeCompleted).
     */
    private function notFinished(Builder $tasks): void
    {
        $tasks->where('status', '!=', self::STATUS_COMPLETED);
    }

    /**
     * Flatten a target into the dashboard row shape.
     *
     * @return array<string, mixed>
     */
    private function decorate(EmployeeTarget $target): array
    {
        $totalTasks = $target->tasks?->count() ?? 0;
        $completedTasks = $target->tasks?->where('status', '=', self::STATUS_COMPLETED)->count() ?? 0;

        $achievement = $totalTasks > 0
            ? round(($completedTasks / $totalTasks) * 100, 2)
            : null;

        $employee = $target->employee;

        return [
            'id' => $target->id,
            'annual_plan_id' => $target->annual_plan_id,
            'academic_year_id' => $target->annualPlan?->academic_year_id,
            'academic_year_name' => $target->annualPlan?->academicYear?->name,
            'employee_id' => $target->employee_id,
            'employee_name' => $employee?->full_name,
            'employee_number' => $employee?->employee_number,
            'department_id' => $employee?->department_id,
            'department_name' => $employee?->department?->name,
            'kpi' => $target->title,
            'description' => $target->description,
            'target' => $target->target_value === null ? null : (float) $target->target_value,
            'target_unit' => $target->target_unit,
            'actual' => $totalTasks > 0 ? $completedTasks : null,
            'tasks_total' => $totalTasks,
            'tasks_completed' => $completedTasks,
            'achievement_pct' => $achievement,
            'stored_status' => $target->status,
            'derived_status' => $this->deriveStatus($target, $totalTasks, $achievement),
            'period' => $this->period($target),
            'start_date' => $target->start_date?->toDateString(),
            'end_date' => $target->end_date?->toDateString(),
        ];
    }

    /**
     * Derive a meaningful status from stored state + real task evidence.
     */
    private function deriveStatus(EmployeeTarget $target, int $totalTasks, ?float $achievement): string
    {
        if ($totalTasks === 0) {
            return $target->status === self::STATUS_COMPLETED
                ? self::STATUS_COMPLETED
                : self::STATUS_NOT_STARTED;
        }

        if ($achievement !== null && $achievement >= 100) {
            return self::STATUS_COMPLETED;
        }

        $expired = $target->end_date !== null
            && $target->end_date->toDateString() < now()->toDateString();

        if ($expired) {
            return self::STATUS_MISSED;
        }

        return self::STATUS_IN_PROGRESS;
    }

    private function period(EmployeeTarget $target): string
    {
        if ($target->start_date === null && $target->end_date === null) {
            return 'No period set';
        }

        $start = $target->start_date?->format('M Y') ?? '—';
        $end = $target->end_date?->format('M Y') ?? '—';

        return $start.' – '.$end;
    }

    /**
     * Mean achievement, or null when no target has linked-task data. Null is
     * deliberate: missing data must never be reported as a 0% achievement.
     *
     * @param  Collection<int, float|null>  $values
     */
    private function average($values): ?float
    {
        $clean = $values->filter(fn ($value) => $value !== null);

        return $clean->isEmpty() ? null : round((float) $clean->avg(), 2);
    }
}
