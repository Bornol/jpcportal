<?php

namespace App\Policies;

use App\Models\EmployeeTarget;
use App\Models\EmployeeTargetRemovalRequest;
use App\Models\User;

/**
 * Server-side authorization for KPI removal requests.
 *
 * Employees may only request removal of their own assigned target; Department
 * Heads may only review requests whose department matches their own (Admins
 * retain a school-wide override). Frontend button visibility is never treated
 * as authorization.
 */
class EmployeeTargetRemovalRequestPolicy
{
    public function viewAny(User $user): bool
    {
        return $user->hasRole('employee')
            || $user->hasRole('department_head')
            || $user->hasRole('admin');
    }

    public function view(User $user, EmployeeTargetRemovalRequest $request): bool
    {
        if ($user->hasRole('admin')) {
            return true;
        }

        if ($this->isOwner($user, $request)) {
            return true;
        }

        return $this->isDepartmentHeadOf($user, (int) $request->department_id);
    }

    /**
     * Employees may request removal only for a target assigned to them.
     */
    public function create(User $user, EmployeeTarget $target): bool
    {
        return $user->hasRole('employee')
            && $target->employee?->user_id === $user->id;
    }

    public function cancel(User $user, EmployeeTargetRemovalRequest $request): bool
    {
        return $this->isOwner($user, $request)
            && $request->isPending()
            && $request->reviewed_at === null;
    }

    public function review(User $user, EmployeeTargetRemovalRequest $request): bool
    {
        if ($user->hasRole('admin')) {
            return true;
        }

        return $user->hasRole('department_head')
            && $this->isDepartmentHeadOf($user, (int) $request->department_id);
    }

    public function delete(User $user, EmployeeTargetRemovalRequest $request): bool
    {
        return false;
    }

    private function isOwner(User $user, EmployeeTargetRemovalRequest $request): bool
    {
        return (int) $request->requested_by === (int) $user->id
            && $request->employee?->user_id === $user->id;
    }

    private function isDepartmentHeadOf(User $user, int $departmentId): bool
    {
        $departmentId = (int) $departmentId;

        return $departmentId > 0
            && (int) ($user->employee?->department_id) === $departmentId;
    }
}
