<?php

namespace Tests\Feature\Api\V1\Targets;

use App\Enums\Role;
use App\Models\Department;
use App\Models\Employee;
use App\Models\EmployeeTarget;
use App\Models\EmployeeTargetRemovalRequest;
use App\Models\Role as RoleModel;
use App\Models\User;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * End-to-end KPI target removal workflow.
 *
 * Employees request removal, only the Department Head of the target's own
 * department may review, approval archives (soft deletes) the target while all
 * history survives, rejection leaves the target active, and both parties are
 * notified through the existing JPC notification inbox.
 */
class EmployeeTargetRemovalWorkflowTest extends TestCase
{
    use RefreshDatabase;

    private Department $department;

    private Department $otherDepartment;

    private User $head;

    private Employee $headEmployee;

    private User $employeeUser;

    private Employee $employee;

    private User $otherHead;

    private Employee $otherHeadEmployee;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed([RolePermissionSeeder::class]);

        $this->department = Department::factory()->create(['name' => 'College of Education']);
        $this->otherDepartment = Department::factory()->create(['name' => 'College of Business']);

        [$this->head, $this->headEmployee] = $this->userWithEmployee(Role::DepartmentHead, $this->department);
        [$this->employeeUser, $this->employee] = $this->userWithEmployee(Role::Employee, $this->department);
        [$this->otherHead, $this->otherHeadEmployee] = $this->userWithEmployee(Role::DepartmentHead, $this->otherDepartment);
    }

    /**
     * @return array{0: User, 1: Employee}
     */
    private function userWithEmployee(Role $role, Department $department): array
    {
        $roleId = RoleModel::query()->where('name', $role->value)->firstOrFail()->id;
        $user = User::factory()->create(['role_id' => $roleId]);
        $employee = Employee::factory()->create([
            'user_id' => $user->id,
            'department_id' => $department->id,
        ]);

        return [$user, $employee];
    }

    private function login(User $user): void
    {
        $this->withHeader('Origin', 'http://localhost:5173');
        $this->actingAs($user, 'sanctum');
    }

    private function makeTarget(array $attributes = []): EmployeeTarget
    {
        return EmployeeTarget::factory()->create(array_merge([
            'employee_id' => $this->employee->id,
            'title' => 'Monthly Faculty Report Completion',
            'status' => 'active',
        ], $attributes));
    }

    private function submitRemoval(EmployeeTarget $target, string $reason = 'This KPI is outside my current job scope and duplicates another target.'): array
    {
        $this->login($this->employeeUser);

        return $this->postJson("/api/v1/employee/targets/{$target->id}/removal-requests", [
            'removal_reason' => $reason,
        ])->assertCreated()->json('data');
    }

    public function test_employee_cannot_directly_delete_an_assigned_target(): void
    {
        $target = $this->makeTarget();
        $this->login($this->employeeUser);

        $this->deleteJson("/api/v1/employee/targets/{$target->id}")->assertStatus(405);

        $this->assertDatabaseHas('employee_targets', [
            'id' => $target->id,
            'deleted_at' => null,
        ]);
    }

    public function test_employee_can_submit_a_reasoned_removal_request_without_removing_the_target(): void
    {
        $target = $this->makeTarget();
        $this->login($this->employeeUser);

        $this->postJson("/api/v1/employee/targets/{$target->id}/removal-requests", [])
            ->assertStatus(422)
            ->assertJsonValidationErrors('removal_reason');

        $data = $this->submitRemoval($target);

        $this->assertSame('pending', $data['status']);
        $this->assertSame('Pending Approval', $data['status_label']);
        $this->assertSame($target->id, $data['target_id']);
        $this->assertSame('Monthly Faculty Report Completion', $data['target_title']);
        $this->assertSame($this->employee->id, $data['employee_id']);
        $this->assertSame($this->department->id, $data['department_id']);
        $this->assertSame($this->employeeUser->id, $this->requestRow($data['id'])->requested_by);
        $this->assertTrue($data['can_cancel']);

        // Submission must not retire the target.
        $this->assertDatabaseHas('employee_targets', ['id' => $target->id, 'deleted_at' => null]);
    }

    public function test_duplicate_pending_requests_are_rejected(): void
    {
        $target = $this->makeTarget();
        $this->submitRemoval($target);

        $this->postJson("/api/v1/employee/targets/{$target->id}/removal-requests", [
            'removal_reason' => 'A second request while the first is still waiting for a decision.',
        ])->assertStatus(422)->assertJsonValidationErrors('removal_reason');

        $this->assertSame(1, EmployeeTargetRemovalRequest::query()
            ->where('employee_target_id', $target->id)
            ->where('status', EmployeeTargetRemovalRequest::STATUS_PENDING)
            ->count());
    }

    public function test_department_head_receives_the_pending_request_and_employee_notification_is_queued(): void
    {
        $target = $this->makeTarget();
        $data = $this->submitRemoval($target);

        $this->assertDatabaseHas('notifications', [
            'user_id' => $this->head->id,
            'type' => 'target_removal_requested',
        ]);

        $this->login($this->head);

        $response = $this->getJson('/api/v1/department-head/removal-requests')
            ->assertOk()
            ->assertJsonFragment([
                'id' => $data['id'],
                'status' => 'pending',
                'status_label' => 'Pending Approval',
                'employee_name' => $this->employee->full_name,
                'department' => $this->department->name,
            ]);

        $this->assertCount(1, $response->json('data'));
        $this->assertTrue($response->json('data.0.can_review'));
    }

    public function test_an_unauthorized_department_head_cannot_review_a_request(): void
    {
        $target = $this->makeTarget();
        $data = $this->submitRemoval($target);

        $this->login($this->otherHead);

        // The other department's queue is empty.
        $this->getJson('/api/v1/department-head/removal-requests')
            ->assertOk()
            ->assertJsonCount(0, 'data');

        $this->getJson("/api/v1/department-head/removal-requests/{$data['id']}")->assertForbidden();
        $this->postJson("/api/v1/department-head/removal-requests/{$data['id']}/approve")->assertForbidden();
        $this->postJson("/api/v1/department-head/removal-requests/{$data['id']}/reject", [
            'review_remarks' => 'Not my department.',
        ])->assertForbidden();

        $this->assertDatabaseHas('employee_target_removal_requests', [
            'id' => $data['id'],
            'status' => 'pending',
            'reviewed_by' => null,
        ]);
        $this->assertDatabaseHas('employee_targets', ['id' => $target->id, 'deleted_at' => null]);
    }

    public function test_authorized_head_approval_archives_the_target_and_preserves_history(): void
    {
        $target = $this->makeTarget();
        $data = $this->submitRemoval($target);

        $this->login($this->head);

        $approved = $this->postJson("/api/v1/department-head/removal-requests/{$data['id']}/approve", [
            'review_remarks' => 'Approved — the KPI is superseded by the new department plan.',
        ])->assertOk()->json('data');

        $this->assertSame('approved', $approved['status']);
        $this->assertSame('Approved', $approved['status_label']);
        $this->assertSame($this->head->id, $this->requestRow($data['id'])->reviewed_by);
        $this->assertNotNull($this->requestRow($data['id'])->reviewed_at);
        $this->assertTrue($approved['target_archived']);

        // Soft delete only: the row survives for historical reporting.
        $this->assertSoftDeleted('employee_targets', ['id' => $target->id]);
        $this->assertNotNull(EmployeeTarget::withTrashed()->find($target->id));
        $this->assertNotEmpty($this->requestRow($data['id'])->target_snapshot);

        // Employee decision notification and append-only audit trail.
        $this->assertDatabaseHas('notifications', [
            'user_id' => $this->employeeUser->id,
            'type' => 'target_removal_approved',
        ]);
        $this->assertDatabaseHas('activity_logs', ['activity_type' => 'target.removal.approved']);

        // Refreshing the review page keeps the decision.
        $this->getJson("/api/v1/department-head/removal-requests/{$data['id']}")
            ->assertOk()
            ->assertJsonPath('data.status', 'approved')
            ->assertJsonPath('data.review_remarks', 'Approved — the KPI is superseded by the new department plan.');
    }

    public function test_rejection_requires_remarks_and_leaves_the_target_active(): void
    {
        $target = $this->makeTarget();
        $data = $this->submitRemoval($target);

        $this->login($this->head);

        $this->postJson("/api/v1/department-head/removal-requests/{$data['id']}/reject", [])
            ->assertStatus(422)
            ->assertJsonValidationErrors('review_remarks');

        $rejected = $this->postJson("/api/v1/department-head/removal-requests/{$data['id']}/reject", [
            'review_remarks' => 'The target is still required by the current department plan.',
        ])->assertOk()->json('data');

        $this->assertSame('rejected', $rejected['status']);
        $this->assertSame('Rejected', $rejected['status_label']);
        $this->assertSame('The target is still required by the current department plan.', $rejected['review_remarks']);

        $this->assertDatabaseHas('employee_targets', ['id' => $target->id, 'deleted_at' => null]);
        $this->assertDatabaseHas('notifications', [
            'user_id' => $this->employeeUser->id,
            'type' => 'target_removal_rejected',
        ]);
        $this->assertDatabaseHas('activity_logs', ['activity_type' => 'target.removal.rejected']);

        // The employee sees the decision after refresh and can request again.
        $this->login($this->employeeUser);
        $this->getJson("/api/v1/employee/targets/{$target->id}/removal-requests")
            ->assertOk()
            ->assertJsonPath('data.0.status', 'rejected')
            ->assertJsonPath('data.0.review_remarks', 'The target is still required by the current department plan.')
            ->assertJsonPath('data.0.can_cancel', false);
    }

    public function test_employee_can_cancel_only_an_unreviewed_pending_request(): void
    {
        $target = $this->makeTarget();
        $data = $this->submitRemoval($target);

        $this->login($this->employeeUser);

        $cancelled = $this->postJson("/api/v1/employee/removal-requests/{$data['id']}/cancel")
            ->assertOk()->json('data');

        $this->assertSame('cancelled', $cancelled['status']);
        $this->assertDatabaseHas('employee_targets', ['id' => $target->id, 'deleted_at' => null]);
        $this->assertDatabaseHas('activity_logs', ['activity_type' => 'target.removal.cancelled']);

        // A reviewed request can no longer be cancelled.
        $second = $this->submitRemoval($target, 'The target no longer matches my assigned duties.');

        $this->login($this->head);
        $this->postJson("/api/v1/department-head/removal-requests/{$second['id']}/reject", [
            'review_remarks' => 'Keep working on it for now.',
        ])->assertOk();

        $this->login($this->employeeUser);
        $this->postJson("/api/v1/employee/removal-requests/{$second['id']}/cancel")->assertForbidden();
        $this->assertDatabaseHas('employee_target_removal_requests', [
            'id' => $second['id'],
            'status' => 'rejected',
        ]);
    }

    public function test_employee_cannot_request_removal_of_another_employees_target(): void
    {
        $otherEmployee = Employee::factory()->create([
            'user_id' => null,
            'department_id' => $this->department->id,
        ]);
        $otherTarget = EmployeeTarget::factory()->create(['employee_id' => $otherEmployee->id]);

        $this->login($this->employeeUser);

        $this->postJson("/api/v1/employee/targets/{$otherTarget->id}/removal-requests", [
            'removal_reason' => 'Trying to remove someone else’s assigned target.',
        ])->assertNotFound();

        $this->assertDatabaseCount('employee_target_removal_requests', 0);
    }

    private function requestRow(int $id): EmployeeTargetRemovalRequest
    {
        return EmployeeTargetRemovalRequest::query()->findOrFail($id);
    }
}
