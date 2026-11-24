<?php

namespace App\Services\DepartmentHead;

use App\Models\AnnualPlan;
use App\Models\Department;
use App\Models\DepartmentPlan;
use App\Models\DepartmentTarget;
use App\Models\Employee;
use App\Models\EmployeeTarget;
use App\Models\Task;
use App\Models\TaskAssignment;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Department Targets & Planning.
 *
 * One source of truth:
 *   DepartmentTarget (KPI) -> Task (deliverable) -> TaskAssignment (employee)
 *   -> TaskReview approval (verification) -> verified completion.
 *
 * Progress is computed ONLY from tasks linked to the target. A deliverable is
 * counted once (distinct task id) and only when every non-cancelled assignment
 * has been approved/completed. Pending submissions never count, so a KPI cannot
 * be inflated before the Department Head verifies the work.
 */
class DepartmentTargetService
{
    private const TASK_COMPLETED = 'completed';

    private const PERCENT_UNITS = ['percent', 'percentage', '%', 'pct'];

    public function __construct(
        private readonly DepartmentHeadContextService $context
    ) {}

    // ─────────────────────────────────────────────────────────────────────────
    // Read
    // ─────────────────────────────────────────────────────────────────────────

    /**
     * @return list<array<string, mixed>>
     */
    public function listTargets(User $user, array $filters = []): array
    {
        $department = $this->context->resolveDepartment($user, $filters['department_id'] ?? null);

        return $this->queryFor($department)
            ->when(
                ! empty($filters['status']) && $filters['status'] !== 'all',
                fn ($query) => $query->where('status', $filters['status']),
            )
            ->orderByDesc('id')
            ->get()
            ->map(fn (DepartmentTarget $target) => $this->decorate($target))
            ->all();
    }

    /**
     * @return array<string, mixed>
     */
    public function showTarget(User $user, int $targetId): array
    {
        return $this->decorate($this->findTarget($user, $targetId));
    }

    /**
     * Options for the department-head planning forms.
     *
     * @return array<string, mixed>
     */
    public function options(User $user, ?int $departmentId = null): array
    {
        $department = $this->context->resolveDepartment($user, $departmentId);

        $plans = DepartmentPlan::query()
            ->where('department_id', $department->id)
            ->with('annualPlan.academicYear')
            ->orderByDesc('id')
            ->get()
            ->map(fn (DepartmentPlan $plan) => [
                'id' => $plan->id,
                'title' => $plan->title,
                'status' => $plan->status,
                'academic_year' => $plan->annualPlan?->academicYear?->name,
            ])->values();

        $employees = Employee::query()
            ->where('department_id', $department->id)
            ->orderBy('last_name')
            ->orderBy('first_name')
            ->get()
            ->map(fn (Employee $employee) => [
                'id' => $employee->id,
                'name' => trim($employee->first_name.' '.$employee->last_name),
                'employee_number' => $employee->employee_number,
                'position' => $employee->position?->name,
            ])->values();

        $tasks = Task::query()
            ->where('department_id', $department->id)
            ->where('status', '!=', 'cancelled')
            ->withCount('assignments')
            ->orderByDesc('id')
            ->limit(200)
            ->get()
            ->map(fn (Task $task) => [
                'id' => $task->id,
                'title' => $task->title,
                'task_code' => $task->task_code,
                'status' => $task->status,
                'department_target_id' => $task->department_target_id,
                'assignments_count' => $task->assignments_count,
            ])->values();

        return [
            'department' => ['id' => $department->id, 'name' => $department->name],
            'plans' => $plans,
            'employees' => $employees,
            'tasks' => $tasks,
            'units' => [
                ['value' => 'percent', 'label' => 'Percent (%)'],
                ['value' => 'deliverables', 'label' => 'Deliverables (count)'],
                ['value' => 'reports', 'label' => 'Reports'],
                ['value' => 'activities', 'label' => 'Activities'],
            ],
            'statuses' => [
                ['value' => 'draft', 'label' => 'Draft'],
                ['value' => 'active', 'label' => 'Active'],
                ['value' => 'completed', 'label' => 'Completed'],
            ],
        ];
    }

    // ─────────────────────────────────────────────────────────────────────────
    // Write
    // ─────────────────────────────────────────────────────────────────────────

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    public function createTarget(User $user, array $data): array
    {
        $department = $this->context->resolveDepartment($user, $data['department_id'] ?? null);
        $plan = $this->resolvePlan($department, $data['department_plan_id'] ?? null);

        $target = DB::transaction(function () use ($user, $department, $plan, $data) {
            return DepartmentTarget::query()->create([
                'department_plan_id' => $plan?->id,
                'department_id' => $department->id,
                'target_name' => $data['target_name'],
                'target_description' => $data['target_description'] ?? null,
                'target_value' => $data['target_value'] ?? null,
                'unit' => $data['unit'] ?? 'percent',
                'start_date' => $data['start_date'] ?? null,
                'end_date' => $data['end_date'] ?? null,
                'status' => $data['status'] ?? 'active',
                'created_by' => $user->id,
            ]);
        });

        return $this->decorate($target->fresh());
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    public function updateTarget(User $user, int $targetId, array $data): array
    {
        $target = $this->findTarget($user, $targetId);
        $department = $this->context->resolveDepartment($user, $data['department_id'] ?? null);

        if ((int) $target->department_id !== (int) $department->id) {
            abort(404, 'Target not found.');
        }

        $attributes = [];

        // Only touch fields that were actually sent. Nullable fields can be
        // explicitly cleared, which array_filter() previously prevented.
        if (array_key_exists('department_plan_id', $data)) {
            $attributes['department_plan_id'] = $this->resolvePlan(
                $department,
                $data['department_plan_id'],
            )?->id;
        }

        foreach ([
            'target_name',
            'target_description',
            'target_value',
            'unit',
            'start_date',
            'end_date',
            'status',
        ] as $field) {
            if (array_key_exists($field, $data)) {
                $attributes[$field] = $data[$field];
            }
        }

        $target->fill($attributes);
        $target->save();

        // Keep provisioned employee targets aligned with the official KPI
        // definition without touching their recorded progress.
        $this->syncEmployeeTargetDefinitions($target);

        return $this->decorate($target->fresh());
    }

    public function deleteTarget(User $user, int $targetId): void
    {
        $target = $this->findTarget($user, $targetId);

        // Soft delete only. Linked tasks and employee targets are preserved so
        // history, reviews and accomplishments remain auditable.
        $target->delete();
    }

    /**
     * Create or reuse the per-employee target that represents this KPI for the
     * given employees. Duplicate KPI rows are never created.
     *
     * @param  list<int>  $employeeIds
     * @return array<string, mixed>
     */
    public function assignEmployees(User $user, int $targetId, array $employeeIds): array
    {
        $target = $this->findTarget($user, $targetId);
        $department = $this->context->resolveDepartment($user);

        $employeeIds = array_values(array_unique(array_map('intval', $employeeIds)));
        $employees = Employee::query()->whereIn('id', $employeeIds)->get()->keyBy('id');

        if ($employees->count() !== count($employeeIds)) {
            throw ValidationException::withMessages([
                'employee_ids' => 'One of the selected employees no longer exists.',
            ]);
        }

        if (! $user->hasRole('admin')) {
            $outside = $employees->contains(
                fn (Employee $employee) => (int) $employee->department_id !== (int) $department->id
            );

            if ($outside) {
                abort(403, 'Cannot assign employees outside your department.');
            }
        }

        $created = 0;
        $reused = 0;

        DB::transaction(function () use ($target, $employees, &$created, &$reused) {
            foreach ($employees as $employee) {
                $existing = EmployeeTarget::query()
                    ->where('employee_id', $employee->id)
                    ->where('department_target_id', $target->id)
                    ->first();

                $this->ensureEmployeeTarget($target, $employee);

                $existing ? $reused++ : $created++;
            }
        });

        return [
            'created' => $created,
            'reused' => $reused,
            'employee_targets' => $target->employeeTargets()->pluck('employee_id')->all(),
        ];
    }

    /**
     * Link an existing department task (a deliverable) to this KPI.
     *
     * @return array<string, mixed>
     */
    public function linkTask(User $user, int $targetId, int $taskId): array
    {
        $target = $this->findTarget($user, $targetId);
        $department = $this->context->resolveDepartment($user);

        $task = Task::query()->findOrFail($taskId);
        $this->context->authorizeTask($department, $task);

        if ($task->status === 'cancelled') {
            throw ValidationException::withMessages([
                'task_id' => 'A cancelled task cannot be linked as a deliverable.',
            ]);
        }

        DB::transaction(function () use ($target, $task) {
            $task->update(['department_target_id' => $target->id]);
            $task->refresh()->load('assignments.employee');
            $this->syncEmployeeTargetsForTask($task);
        });

        return $this->decorate($target->fresh());
    }

    /**
     * Unlink a deliverable without deleting the task or its history.
     *
     * @return array<string, mixed>
     */
    public function unlinkTask(User $user, int $targetId, int $taskId): array
    {
        $target = $this->findTarget($user, $targetId);
        $department = $this->context->resolveDepartment($user);

        $task = Task::query()->findOrFail($taskId);
        $this->context->authorizeTask($department, $task);

        if ((int) $task->department_target_id !== (int) $target->id) {
            throw ValidationException::withMessages([
                'task_id' => 'This task is not linked to the selected target.',
            ]);
        }

        $task->update([
            'department_target_id' => null,
            'employee_target_id' => null,
        ]);

        return $this->decorate($target->fresh());
    }

    // ─────────────────────────────────────────────────────────────────────────
    // Cross-module synchronisation
    // ─────────────────────────────────────────────────────────────────────────

    /**
     * Ensure every assigned employee has an individual target for the task's
     * department KPI, and point single-assignee tasks at that target.
     *
     * Called after a department task is created or its assignees change.
     */
    public function syncEmployeeTargetsForTask(Task $task): void
    {
        if ($task->department_target_id === null) {
            return;
        }

        $target = DepartmentTarget::query()->find($task->department_target_id);

        if ($target === null) {
            return;
        }

        $task->loadMissing('assignments.employee');

        $createdTargets = [];

        foreach ($task->assignments as $assignment) {
            if ($assignment->employee === null || $assignment->status === 'cancelled') {
                continue;
            }

            $createdTargets[] = $this->ensureEmployeeTarget($target, $assignment->employee);
        }

        // A task belongs to exactly one employee target. Only single-assignee
        // tasks can be represented by the single FK; multi-assignee progress is
        // still derived through the department target + assignment pair.
        if (count($createdTargets) === 1 && $task->employee_target_id === null) {
            $task->update(['employee_target_id' => $createdTargets[0]->id]);
        }
    }

    /**
     * Idempotently provision one employee target per employee for the KPI.
     */
    public function ensureEmployeeTarget(DepartmentTarget $target, Employee $employee): EmployeeTarget
    {
        $target->loadMissing('departmentPlan');

        $annualPlanId = $target->departmentPlan?->annual_plan_id
            ?? AnnualPlan::query()->where('department_id', $target->department_id)->orderByDesc('id')->value('id')
            ?? AnnualPlan::query()->orderByDesc('id')->value('id');

        if ($annualPlanId === null) {
            throw ValidationException::withMessages([
                'annual_plan_id' => 'An annual plan is required before targets can be assigned to employees.',
            ]);
        }

        return EmployeeTarget::query()->firstOrCreate(
            [
                'employee_id' => $employee->id,
                'department_target_id' => $target->id,
            ],
            [
                'annual_plan_id' => $annualPlanId,
                'title' => $target->target_name,
                'description' => $target->target_description,
                'target_value' => $target->target_value,
                'target_unit' => $target->unit,
                'start_date' => $target->start_date,
                'end_date' => $target->end_date,
                'status' => $target->status === 'draft' ? 'draft' : 'active',
            ],
        );
    }

    // ─────────────────────────────────────────────────────────────────────────
    // Progress engine
    // ─────────────────────────────────────────────────────────────────────────

    /**
     * @return array<string, mixed>
     */
    private function decorate(DepartmentTarget $target): array
    {
        $target->loadMissing([
            'departmentPlan.annualPlan.academicYear',
            'employeeTargets.employee',
            'tasks.assignments.employee',
            'tasks.assignments.reviews',
        ]);

        $deliverables = $target->tasks
            ->where('status', '!=', 'cancelled')
            ->unique('id')
            ->values();

        $deliverableRows = $deliverables->map(fn (Task $task) => $this->presentDeliverable($task))->values();

        $total = $deliverables->count();
        $verified = $deliverableRows->where('is_verified', true)->count();

        $unit = strtolower((string) ($target->unit ?? ''));
        $isPercent = in_array($unit, self::PERCENT_UNITS, true)
            || ($unit === '' && (float) ($target->target_value ?? 0) === 100.0);

        $configured = $target->target_value === null ? null : (float) $target->target_value;

        if ($isPercent) {
            $measured = $total > 0 ? round(($verified / $total) * 100, 2) : null;
            $goal = $configured !== null && $configured > 0 ? $configured : 100.0;
            $progress = $measured === null
                ? null
                : round(min(100, ($measured / $goal) * 100), 1);
            $displayTarget = (int) round($goal);
            $remaining = max(0, $total - $verified);
            $achieved = $measured !== null && $measured >= $goal;
        } else {
            $goal = $configured !== null && $configured > 0 ? $configured : (float) $total;
            $progress = $goal > 0
                ? round(min(100, ($verified / $goal) * 100), 1)
                : null;
            $measured = $total > 0 ? round(($verified / $total) * 100, 2) : null;
            $displayTarget = (int) round($goal);
            $remaining = max(0, (int) round($goal) - $verified);
            $achieved = $goal > 0 ? $verified >= $goal : ($total > 0 && $verified === $total);
        }

        $isAtRisk = $progress !== null && $progress < 50 && Carbon::now()->month >= 6;

        $status = match (true) {
            $progress === null => 'Not Started',
            $achieved => 'Completed',
            $isAtRisk => 'At Risk',
            default => 'In Progress',
        };

        return [
            'id' => $target->id,
            'department_id' => $target->department_id,
            'department_plan_id' => $target->department_plan_id,
            'department_plan_title' => $target->departmentPlan?->title,
            'name' => $target->target_name,
            'description' => $target->target_description,
            'target_unit' => $target->unit,
            'academic_year' => $target->departmentPlan?->annualPlan?->academicYear?->name,
            'target' => $displayTarget,
            'configured_target' => $configured,
            'completed' => $verified,
            'remaining' => $remaining,
            'deliverables_total' => $total,
            'deliverables_verified' => $verified,
            'deliverables_pending' => $total - $verified,
            'measured_value' => $measured,
            'progress_percent' => $progress ?? 0,
            'has_evidence' => $total > 0,
            'is_achieved' => $achieved,
            'is_at_risk' => $isAtRisk,
            'status' => $status,
            'stored_status' => $target->status,
            'start_date' => $target->start_date?->toDateString(),
            'end_date' => $target->end_date?->toDateString(),
            'deadline' => $target->end_date?->toDateString(),
            'employee_targets_count' => $target->employeeTargets->count(),
            'assignees' => $target->employeeTargets
                ->map(fn (EmployeeTarget $employeeTarget) => [
                    'employee_target_id' => $employeeTarget->id,
                    'employee_id' => $employeeTarget->employee_id,
                    'name' => $employeeTarget->employee?->full_name
                        ?? trim(($employeeTarget->employee?->first_name ?? '').' '.($employeeTarget->employee?->last_name ?? '')),
                    'employee_number' => $employeeTarget->employee?->employee_number,
                    'status' => $employeeTarget->status,
                ])->values(),
            'deliverables' => $deliverableRows,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function presentDeliverable(Task $task): array
    {
        $assignments = $task->assignments
            ->where('status', '!=', 'cancelled')
            ->values();

        $verified = $this->taskIsVerified($task);

        return [
            'task_id' => $task->id,
            'task_code' => $task->task_code,
            'title' => $task->title,
            'status' => $task->status,
            'is_verified' => $verified,
            'verification_state' => $verified ? 'verified' : 'pending',
            'due_date' => $task->due_date?->toDateString(),
            'assignments_total' => $assignments->count(),
            'assignments_verified' => $assignments->where('status', self::TASK_COMPLETED)->count(),
            'assignees' => $assignments->map(fn (TaskAssignment $assignment) => [
                'assignment_id' => $assignment->id,
                'employee_id' => $assignment->employee_id,
                'name' => $assignment->employee?->full_name
                    ?? trim(($assignment->employee?->first_name ?? '').' '.($assignment->employee?->last_name ?? '')),
                'status' => $assignment->status,
                'progress' => (int) ($assignment->progress_percentage ?? 0),
            ])->values(),
        ];
    }

    /**
     * A deliverable is verified only when every active assignment has been
     * approved (status completed). Submitted/under-review work never counts.
     */
    private function taskIsVerified(Task $task): bool
    {
        $assignments = $task->assignments->where('status', '!=', 'cancelled');

        if ($assignments->isEmpty()) {
            return $task->status === self::TASK_COMPLETED;
        }

        return $assignments->every(fn (TaskAssignment $assignment) => $assignment->status === self::TASK_COMPLETED);
    }

    private function queryFor(Department $department)
    {
        return DepartmentTarget::query()
            ->where('department_id', $department->id)
            ->with([
                'departmentPlan.annualPlan.academicYear',
                'employeeTargets.employee',
                'tasks.assignments.employee',
                'tasks.assignments.reviews',
            ]);
    }

    private function findTarget(User $user, int $targetId): DepartmentTarget
    {
        $department = $this->context->resolveDepartment($user);

        $target = $this->queryFor($department)->whereKey($targetId)->first();

        if ($target === null) {
            abort(404, 'Department target not found.');
        }

        return $target;
    }

    private function resolvePlan(Department $department, mixed $planId): ?DepartmentPlan
    {
        if ($planId === null || $planId === '') {
            return null;
        }

        $plan = DepartmentPlan::query()->whereKey($planId)->first();

        if ($plan === null || (int) $plan->department_id !== (int) $department->id) {
            throw ValidationException::withMessages([
                'department_plan_id' => 'The selected department plan does not belong to your department.',
            ]);
        }

        return $plan;
    }

    private function syncEmployeeTargetDefinitions(DepartmentTarget $target): void
    {
        $target->loadMissing(['employeeTargets', 'departmentPlan']);

        foreach ($target->employeeTargets as $employeeTarget) {
            if ($employeeTarget->status === 'completed') {
                continue;
            }

            $employeeTarget->update([
                'title' => $target->target_name,
                'description' => $target->target_description,
                'target_value' => $target->target_value,
                'target_unit' => $target->unit,
                'start_date' => $target->start_date,
                'end_date' => $target->end_date,
            ]);
        }
    }
}
