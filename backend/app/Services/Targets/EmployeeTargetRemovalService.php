<?php

namespace App\Services\Targets;

use App\Models\Employee;
use App\Models\EmployeeTarget;
use App\Models\EmployeeTargetRemovalRequest;
use App\Models\User;
use App\Services\Audit\ActivityLogger;
use App\Services\DepartmentHead\DepartmentHeadContextService;
use App\Services\Notifications\NotificationService;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

/**
 * KPI target removal workflow.
 *
 * Submission never touches the target. Approval is the only path that retires
 * it, and it uses the existing EmployeeTarget soft delete so task assignments,
 * submissions, progress rows, reviews and audit logs remain intact.
 */
class EmployeeTargetRemovalService
{
    public function __construct(
        private readonly DepartmentHeadContextService $context,
        private readonly ActivityLogger $activityLogger,
        private readonly NotificationService $notifications,
    ) {}

    /**
     * Requests for one of the caller's own targets.
     *
     * @return list<array<string, mixed>>
     */
    public function forTarget(User $user, int $targetId): array
    {
        $employee = $this->requireEmployee($user);
        $target = EmployeeTarget::query()
            ->whereKey($targetId)
            ->where('employee_id', $employee->id)
            ->first();

        if ($target === null) {
            abort(404, 'Target not found.');
        }

        return $this->queryFor()
            ->where('employee_target_id', $target->id)
            ->orderByDesc('id')
            ->get()
            ->map(fn (EmployeeTargetRemovalRequest $request) => $this->present($request, $user))
            ->values()
            ->all();
    }

    /**
     * @return array<string, mixed>
     */
    public function requestRemoval(User $user, int $targetId, string $reason): array
    {
        $employee = $this->requireEmployee($user);
        $target = EmployeeTarget::query()
            ->with('employee')
            ->whereKey($targetId)
            ->where('employee_id', $employee->id)
            ->first();

        if ($target === null) {
            abort(404, 'Target not found.');
        }

        Gate::authorize('create', [EmployeeTargetRemovalRequest::class, $target]);

        $request = DB::transaction(function () use ($target, $employee, $user, $reason): EmployeeTargetRemovalRequest {
            // Serialize submissions for the same target so two concurrent
            // attempts cannot create duplicate pending requests.
            $lockedTarget = EmployeeTarget::query()->whereKey($target->id)->lockForUpdate()->firstOrFail();

            $pending = EmployeeTargetRemovalRequest::query()
                ->where('employee_target_id', $lockedTarget->id)
                ->where('status', EmployeeTargetRemovalRequest::STATUS_PENDING)
                ->lockForUpdate()
                ->exists();

            if ($pending) {
                throw ValidationException::withMessages([
                    'removal_reason' => 'A removal request for this target is already pending approval.',
                ]);
            }

            if ($employee->department_id === null) {
                throw ValidationException::withMessages([
                    'removal_reason' => 'Your employee profile is not assigned to a department.',
                ]);
            }

            $request = EmployeeTargetRemovalRequest::query()->create([
                'employee_target_id' => $lockedTarget->id,
                'employee_id' => $employee->id,
                'department_id' => $employee->department_id,
                'requested_by' => $user->id,
                'removal_reason' => $reason,
                'status' => EmployeeTargetRemovalRequest::STATUS_PENDING,
            ]);

            $this->activityLogger->log(
                'target.removal.requested',
                'Requested removal of an assigned KPI target.',
                $user,
                $request,
                [
                    'employee_target_id' => $lockedTarget->id,
                    'department_id' => $employee->department_id,
                    'reason' => $reason,
                ],
            );

            return $request;
        });

        $request = $request->fresh(['target', 'employee.department', 'requestedBy', 'reviewedBy']);
        $this->notifications->sendTargetRemovalRequested($request);

        return $this->present($request, $user);
    }

    /**
     * @return array<string, mixed>
     */
    public function cancel(User $user, int $requestId): array
    {
        $request = $this->findRequest($requestId);

        Gate::authorize('cancel', $request);

        $request = DB::transaction(function () use ($request, $user): EmployeeTargetRemovalRequest {
            $locked = EmployeeTargetRemovalRequest::query()->whereKey($request->id)->lockForUpdate()->firstOrFail();

            if (! $locked->isPending() || $locked->reviewed_at !== null) {
                throw ValidationException::withMessages([
                    'status' => 'Only a pending request that has not been reviewed can be cancelled.',
                ]);
            }

            $locked->forceFill([
                'status' => EmployeeTargetRemovalRequest::STATUS_CANCELLED,
                'cancelled_at' => Carbon::now(),
            ])->save();

            $this->activityLogger->log(
                'target.removal.cancelled',
                'Cancelled a pending KPI target removal request.',
                $user,
                $locked,
                ['employee_target_id' => $locked->employee_target_id],
            );

            return $locked;
        });

        return $this->present($request->fresh(['target', 'employee.department', 'requestedBy', 'reviewedBy']), $user);
    }

    /**
     * Department-scoped review queue for the Department Head.
     *
     * @param  array<string, mixed>  $filters
     * @return list<array<string, mixed>>
     */
    public function listForDepartment(User $user, array $filters = []): array
    {
        $department = $this->context->resolveDepartment($user, $filters['department_id'] ?? null);

        return $this->queryFor()
            ->where('department_id', $department->id)
            ->when(
                ! empty($filters['status']) && $filters['status'] !== 'all',
                fn ($query) => $query->where('status', $filters['status']),
            )
            ->when(
                ! empty($filters['search']),
                function ($query) use ($filters) {
                    $term = '%'.str_replace(['%', '_'], ['\%', '\_'], (string) $filters['search']).'%';
                    $query->where(function ($inner) use ($term) {
                        $inner->where('removal_reason', 'like', $term)
                            ->orWhereHas('employee', fn ($employee) => $employee
                                ->where('first_name', 'like', $term)
                                ->orWhere('last_name', 'like', $term))
                            ->orWhereHas('target', fn ($target) => $target->where('title', 'like', $term));
                    });
                },
            )
            ->orderByRaw("CASE WHEN status = 'pending' THEN 0 ELSE 1 END")
            ->orderByDesc('id')
            ->get()
            ->map(fn (EmployeeTargetRemovalRequest $request) => $this->present($request, $user))
            ->values()
            ->all();
    }

    /**
     * @return array<string, mixed>
     */
    public function show(User $user, int $requestId): array
    {
        $request = $this->findRequest($requestId);
        Gate::authorize('view', $request);

        return $this->present($request, $user);
    }

    /**
     * Approve removal: archive (soft delete) the target but keep all history.
     *
     * @return array<string, mixed>
     */
    public function approve(User $user, int $requestId, ?string $remarks = null): array
    {
        $request = $this->findRequest($requestId);
        Gate::authorize('review', $request);

        $request = DB::transaction(function () use ($request, $user, $remarks): EmployeeTargetRemovalRequest {
            $locked = EmployeeTargetRemovalRequest::query()->whereKey($request->id)->lockForUpdate()->firstOrFail();

            if (! $locked->isPending()) {
                throw ValidationException::withMessages([
                    'status' => 'This removal request has already been reviewed.',
                ]);
            }

            $target = EmployeeTarget::withTrashed()->whereKey($locked->employee_target_id)->lockForUpdate()->first();

            if ($target === null) {
                throw ValidationException::withMessages(['target' => 'The KPI target no longer exists.']);
            }

            $snapshot = [
                'id' => $target->id,
                'title' => $target->title,
                'description' => $target->description,
                'target_value' => $target->target_value,
                'target_unit' => $target->target_unit,
                'start_date' => $target->start_date?->toDateString(),
                'end_date' => $target->end_date?->toDateString(),
                'status' => $target->status,
                'employee_id' => $target->employee_id,
                'department_target_id' => $target->department_target_id,
                'tasks_count' => $target->tasks()->count(),
                'archived_at' => Carbon::now()->toIso8601String(),
            ];

            $locked->forceFill([
                'status' => EmployeeTargetRemovalRequest::STATUS_APPROVED,
                'reviewed_by' => $user->id,
                'reviewed_at' => Carbon::now(),
                'review_remarks' => $remarks,
                'target_snapshot' => $snapshot,
            ])->save();

            if (! $target->trashed()) {
                // Soft delete only: tasks, assignments, submissions, progress
                // rows, reviews and activity logs stay available for audit.
                $target->delete();
            }

            $this->activityLogger->log(
                'target.removal.approved',
                'Approved removal of a KPI target; the target was archived.',
                $user,
                $locked,
                [
                    'employee_target_id' => $locked->employee_target_id,
                    'employee_id' => $locked->employee_id,
                    'department_id' => $locked->department_id,
                    'review_remarks' => $remarks,
                    'snapshot' => $snapshot,
                ],
            );

            return $locked;
        });

        $request = $request->fresh(['target', 'employee.department', 'requestedBy', 'reviewedBy']);
        $this->notifications->sendTargetRemovalDecision($request);

        return $this->present($request, $user);
    }

    /**
     * Reject removal with mandatory remarks; the target stays active.
     *
     * @return array<string, mixed>
     */
    public function reject(User $user, int $requestId, string $remarks): array
    {
        $request = $this->findRequest($requestId);
        Gate::authorize('review', $request);

        if (trim($remarks) === '') {
            throw ValidationException::withMessages([
                'review_remarks' => 'Remarks are required when rejecting a removal request.',
            ]);
        }

        $request = DB::transaction(function () use ($request, $user, $remarks): EmployeeTargetRemovalRequest {
            $locked = EmployeeTargetRemovalRequest::query()->whereKey($request->id)->lockForUpdate()->firstOrFail();

            if (! $locked->isPending()) {
                throw ValidationException::withMessages([
                    'status' => 'This removal request has already been reviewed.',
                ]);
            }

            $locked->forceFill([
                'status' => EmployeeTargetRemovalRequest::STATUS_REJECTED,
                'reviewed_by' => $user->id,
                'reviewed_at' => Carbon::now(),
                'review_remarks' => trim($remarks),
            ])->save();

            $this->activityLogger->log(
                'target.removal.rejected',
                'Rejected a KPI target removal request; the target remains active.',
                $user,
                $locked,
                [
                    'employee_target_id' => $locked->employee_target_id,
                    'employee_id' => $locked->employee_id,
                    'department_id' => $locked->department_id,
                    'review_remarks' => trim($remarks),
                ],
            );

            return $locked;
        });

        $request = $request->fresh(['target', 'employee.department', 'requestedBy', 'reviewedBy']);
        $this->notifications->sendTargetRemovalDecision($request);

        return $this->present($request, $user);
    }

    // ─────────────────────────────────────────────────────────────────────────

    private function queryFor()
    {
        return EmployeeTargetRemovalRequest::query()->with([
            'target' => fn ($query) => $query->withTrashed(),
            'employee.department:id,name',
            'department:id,name',
            'requestedBy:id,name',
            'reviewedBy:id,name',
        ]);
    }

    private function findRequest(int $requestId): EmployeeTargetRemovalRequest
    {
        $request = $this->queryFor()->whereKey($requestId)->first();

        if ($request === null) {
            abort(404, 'Removal request not found.');
        }

        return $request;
    }

    private function requireEmployee(User $user): Employee
    {
        $employee = $user->employee;

        if ($employee === null) {
            abort(403, 'No employee profile linked to this account.');
        }

        return $employee;
    }

    /**
     * @return array<string, mixed>
     */
    private function present(EmployeeTargetRemovalRequest $request, User $viewer): array
    {
        $target = $request->target;
        $snapshot = $request->target_snapshot ?? [];
        $employee = $request->employee;

        return [
            'id' => $request->id,
            'target_id' => $request->employee_target_id,
            'target_title' => $target?->title ?? ($snapshot['title'] ?? 'Archived target'),
            'target_description' => $target?->description ?? ($snapshot['description'] ?? null),
            'target_value' => $target?->target_value ?? ($snapshot['target_value'] ?? null),
            'target_unit' => $target?->target_unit ?? ($snapshot['target_unit'] ?? null),
            'target_archived' => $target?->trashed() ?? ($snapshot !== []),
            'employee_id' => $request->employee_id,
            'employee_name' => $employee?->full_name
                ?? trim(($employee?->first_name ?? '').' '.($employee?->last_name ?? '')),
            'employee_number' => $employee?->employee_number,
            'department_id' => $request->department_id,
            'department' => $request->department?->name ?? $employee?->department?->name,
            'requested_by' => $request->requestedBy?->name,
            'removal_reason' => $request->removal_reason,
            'status' => $request->status,
            'status_label' => $request->statusLabel(),
            'reviewed_by' => $request->reviewedBy?->name,
            'review_remarks' => $request->review_remarks,
            'reviewed_at' => $request->reviewed_at?->toIso8601String(),
            'cancelled_at' => $request->cancelled_at?->toIso8601String(),
            'created_at' => $request->created_at?->toIso8601String(),
            'can_cancel' => Gate::forUser($viewer)->allows('cancel', $request),
            'can_review' => $request->isPending() && Gate::forUser($viewer)->allows('review', $request),
        ];
    }
}
