<?php

namespace Tests\Feature\Api\V1\DepartmentHead;

use App\Enums\Role;
use App\Models\Department;
use App\Models\DepartmentPlan;
use App\Models\Employee;
use App\Models\EmployeeTarget;
use App\Models\Role as RoleModel;
use App\Models\Task;
use App\Models\TaskAssignment;
use App\Models\User;
use App\Services\TaskManagement\TaskReviewService;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * End-to-end integration of Department Targets & Planning with Employee
 * My Targets. Every assertion reads through the API so the test proves the
 * whole chain: KPI -> deliverable/task -> assignment -> verification ->
 * department progress -> employee progress -> AI suggestions.
 */
class DepartmentTargetIntegrationTest extends TestCase
{
    use RefreshDatabase;

    private Department $department;

    private Department $otherDepartment;

    private User $head;

    private Employee $headEmployee;

    private User $employeeUser;

    private Employee $employee;

    private User $otherEmployeeUser;

    private Employee $otherEmployee;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed([RolePermissionSeeder::class]);

        $this->department = Department::factory()->create(['name' => 'College of Education']);
        $this->otherDepartment = Department::factory()->create(['name' => 'College of Business']);

        [$this->head, $this->headEmployee] = $this->userWithEmployee(Role::DepartmentHead, $this->department);
        [$this->employeeUser, $this->employee] = $this->userWithEmployee(Role::Employee, $this->department);
        [$this->otherEmployeeUser, $this->otherEmployee] = $this->userWithEmployee(Role::Employee, $this->otherDepartment);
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

    private function createPlan(Department $department): DepartmentPlan
    {
        return DepartmentPlan::factory()->create(['department_id' => $department->id]);
    }

    /**
     * @return array<string, mixed>
     */
    private function createTarget(string $name = 'Monthly Faculty Report Completion'): array
    {
        $plan = $this->createPlan($this->department);

        return $this->postJson('/api/v1/department-head/targets', [
            'department_plan_id' => $plan->id,
            'target_name' => $name,
            'target_description' => 'All faculty submit the monthly report.',
            'target_value' => 100,
            'unit' => 'percent',
            'start_date' => now()->startOfMonth()->toDateString(),
            'end_date' => now()->endOfMonth()->toDateString(),
            'status' => 'active',
        ])->assertCreated()->json('data');
    }

    private function createTaskFor(int $departmentTargetId, Employee $assignee, string $status = 'assigned'): Task
    {
        $this->login($this->head);

        $response = $this->postJson('/api/v1/department-head/tasks', [
            'title' => 'Submit monthly faculty report',
            'deadline' => now()->addDays(5)->toDateString(),
            'assigned_employee_ids' => [$assignee->id],
            'department_target_id' => $departmentTargetId,
        ])->assertCreated();

        return Task::query()->findOrFail($response->json('data.id'));
    }

    public function test_kpi_deliverable_assignment_reaches_the_correct_employee(): void
    {
        $this->login($this->head);
        $target = $this->createTarget();
        $task = $this->createTaskFor($target['id'], $this->employee);

        // The employee target is provisioned once and linked to the official KPI.
        $employeeTarget = EmployeeTarget::query()
            ->where('employee_id', $this->employee->id)
            ->where('department_target_id', $target['id'])
            ->first();

        $this->assertNotNull($employeeTarget);
        $this->assertSame('Monthly Faculty Report Completion', $employeeTarget->title);
        $this->assertSame($employeeTarget->id, $task->fresh()->employee_target_id);

        $this->login($this->employeeUser);
        $response = $this->getJson('/api/v1/employee/targets')->assertOk();

        $this->assertCount(1, $response->json('data.items'));
        $item = $response->json('data.items.0');
        $this->assertSame($target['id'], $item['department_target_id']);
        $this->assertSame('College of Education', $item['assigned_department']);
        $this->assertSame('Monthly Faculty Report Completion', $item['title']);
    }

    public function test_employee_only_sees_their_own_targets(): void
    {
        $this->login($this->head);
        $this->createTarget();

        EmployeeTarget::factory()->create([
            'employee_id' => $this->otherEmployee->id,
            'title' => 'OTHER EMPLOYEE TARGET',
        ]);

        $this->login($this->employeeUser);
        $response = $this->getJson('/api/v1/employee/targets')->assertOk();

        $this->assertCount(0, $response->json('data.items'));
        $this->assertSame(0, $response->json('data.summary.total'));
    }

    public function test_submitted_work_is_pending_until_authorised_review(): void
    {
        $this->login($this->head);
        $target = $this->createTarget();
        $task = $this->createTaskFor($target['id'], $this->employee);

        $assignment = TaskAssignment::query()->where('task_id', $task->id)->firstOrFail();
        $assignment->update(['status' => 'submitted', 'progress_percentage' => 100]);
        $task->update(['status' => 'submitted']);

        $this->login($this->head);
        $response = $this->getJson('/api/v1/department-head/targets')->assertOk();
        $row = $response->json('data.0');

        $this->assertSame(0, $row['deliverables_verified']);
        $this->assertSame(1, $row['deliverables_pending']);
        $this->assertEquals(0, $row['progress_percent']);
        $this->assertSame('pending', $row['deliverables'][0]['verification_state']);

        // Employee progress must not count the unverified submission either.
        $this->login($this->employeeUser);
        $employeeRow = $this->getJson('/api/v1/employee/targets')->assertOk()->json('data.items.0');
        $this->assertEquals(0, $employeeRow['progress']);
    }

    public function test_department_head_verification_updates_department_and_employee_progress(): void
    {
        $this->login($this->head);
        $target = $this->createTarget();
        $task = $this->createTaskFor($target['id'], $this->employee);

        $assignment = TaskAssignment::query()->where('task_id', $task->id)->firstOrFail();
        $assignment->update(['status' => 'submitted', 'progress_percentage' => 100]);
        $task->update(['status' => 'submitted']);

        app(TaskReviewService::class)->approve($assignment->fresh(), $this->head, 'Verified.');

        $this->login($this->head);
        $row = $this->getJson('/api/v1/department-head/targets')->assertOk()->json('data.0');

        $this->assertSame(1, $row['deliverables_verified']);
        $this->assertSame(0, $row['deliverables_pending']);
        $this->assertSame(100.0, (float) $row['progress_percent']);
        $this->assertSame('Completed', $row['status']);

        $this->login($this->employeeUser);
        $employeeRow = $this->getJson('/api/v1/employee/targets')->assertOk()->json('data.items.0');

        $this->assertSame(100, (int) $employeeRow['progress']);
        $this->assertSame(1, $employeeRow['tasks_completed']);
        $this->assertSame(1, $employeeRow['tasks_total']);
    }

    public function test_the_same_accomplishment_is_not_counted_twice(): void
    {
        $this->login($this->head);
        $target = $this->createTarget();
        $task = $this->createTaskFor($target['id'], $this->employee);

        $assignment = TaskAssignment::query()->where('task_id', $task->id)->firstOrFail();
        $assignment->update(['status' => 'submitted', 'progress_percentage' => 100]);
        $task->update(['status' => 'submitted']);
        app(TaskReviewService::class)->approve($assignment->fresh(), $this->head, 'Verified.');

        // Re-link the same deliverable (idempotent) and re-read the KPI.
        $this->login($this->head);
        $this->postJson("/api/v1/department-head/targets/{$target['id']}/tasks", [
            'task_id' => $task->id,
        ])->assertOk();

        $row = $this->getJson('/api/v1/department-head/targets')->assertOk()->json('data.0');

        $this->assertSame(1, $row['deliverables_total']);
        $this->assertSame(1, $row['deliverables_verified']);
        $this->assertSame(100.0, (float) $row['progress_percent']);
    }

    public function test_department_records_do_not_leak_across_departments(): void
    {
        $this->login($this->head);
        $target = $this->createTarget();
        $task = $this->createTaskFor($target['id'], $this->employee);

        // The other department's employee never sees the target.
        $this->login($this->otherEmployeeUser);
        $this->getJson('/api/v1/employee/targets')
            ->assertOk()
            ->assertJsonCount(0, 'data.items');

        // And the head cannot assign an employee outside their department.
        $this->login($this->head);
        $this->postJson("/api/v1/department-head/targets/{$target['id']}/assign", [
            'employee_ids' => [$this->otherEmployee->id],
        ])->assertForbidden();

        // Nor link another department's task.
        $otherTask = Task::factory()->create([
            'department_id' => $this->otherDepartment->id,
            'created_by' => $this->head->id,
        ]);
        $this->postJson("/api/v1/department-head/targets/{$target['id']}/tasks", [
            'task_id' => $otherTask->id,
        ])->assertForbidden();

        // A head from another department cannot see this KPI by id.
        [$otherHead] = $this->userWithEmployee(Role::DepartmentHead, $this->otherDepartment);
        $this->login($otherHead);
        $this->getJson("/api/v1/department-head/targets/{$target['id']}")->assertNotFound();

        $this->assertSame($target['id'], $task->fresh()->department_target_id);
    }

    public function test_employee_without_targets_gets_empty_state_and_exact_ai_message(): void
    {
        $this->login($this->employeeUser);

        $this->getJson('/api/v1/employee/targets')
            ->assertOk()
            ->assertJsonCount(0, 'data.items')
            ->assertJsonPath('data.summary.total', 0);

        $this->getJson('/api/v1/employee/targets/suggestions')
            ->assertOk()
            ->assertJsonPath('data.available', false)
            ->assertJsonPath('data.targets_analyzed', 0)
            ->assertJsonPath(
                'data.no_data_reason',
                'No targets are assigned to you yet, so there is nothing to analyse.',
            );
    }

    public function test_ai_suggestions_use_real_assigned_targets_and_verified_progress(): void
    {
        $this->login($this->head);
        $target = $this->createTarget();
        $task = $this->createTaskFor($target['id'], $this->employee);

        $assignment = TaskAssignment::query()->where('task_id', $task->id)->firstOrFail();
        $assignment->update(['status' => 'submitted', 'progress_percentage' => 100]);
        $task->update(['status' => 'submitted']);
        app(TaskReviewService::class)->approve($assignment->fresh(), $this->head, 'Verified.');

        $this->login($this->employeeUser);
        $response = $this->getJson('/api/v1/employee/targets/suggestions')->assertOk();

        $this->assertTrue($response->json('data.available'));
        $this->assertSame(1, $response->json('data.targets_analyzed'));

        foreach ($response->json('data.suggestions') as $suggestion) {
            $this->assertSame($target['id'], $suggestion['target_id']);
        }
    }

    public function test_kpi_can_be_created_without_a_department_plan(): void
    {
        $this->login($this->head);

        $response = $this->postJson('/api/v1/department-head/targets', [
            'target_name' => 'KPI Without Plan',
            'target_description' => 'Optional plan coverage.',
            'target_value' => 100,
            'unit' => 'percent',
            'start_date' => now()->startOfMonth()->toDateString(),
            'end_date' => now()->endOfMonth()->toDateString(),
            'status' => 'active',
            'department_plan_id' => null,
        ])->assertCreated();

        $id = $response->json('data.id');
        $this->assertNull($response->json('data.department_plan_id'));
        $this->assertNull($response->json('data.department_plan_title'));

        $this->assertDatabaseHas('department_targets', [
            'id' => $id,
            'department_plan_id' => null,
            'department_id' => $this->department->id,
            'target_name' => 'KPI Without Plan',
        ]);

        $row = $this->getJson('/api/v1/department-head/targets')
            ->assertOk()
            ->json('data.0');

        $this->assertSame($id, $row['id']);
        $this->assertNull($row['department_plan_id']);
    }

    public function test_kpi_can_be_created_with_an_existing_department_plan(): void
    {
        $plan = $this->createPlan($this->department);
        $this->login($this->head);

        $response = $this->postJson('/api/v1/department-head/targets', [
            'department_plan_id' => $plan->id,
            'target_name' => 'KPI With Plan',
            'target_value' => 12,
            'unit' => 'deliverables',
            'status' => 'active',
        ])->assertCreated();

        $this->assertSame($plan->id, $response->json('data.department_plan_id'));
        $this->assertSame($plan->title, $response->json('data.department_plan_title'));

        $this->assertDatabaseHas('department_targets', [
            'id' => $response->json('data.id'),
            'department_plan_id' => $plan->id,
            'department_id' => $this->department->id,
        ]);
    }

    public function test_a_plan_from_another_department_is_rejected(): void
    {
        $foreignPlan = $this->createPlan($this->otherDepartment);
        $this->login($this->head);

        $this->postJson('/api/v1/department-head/targets', [
            'department_plan_id' => $foreignPlan->id,
            'target_name' => 'Foreign Plan KPI',
            'target_value' => 100,
            'unit' => 'percent',
        ])->assertStatus(422)->assertJsonValidationErrors('department_plan_id');

        $this->assertDatabaseMissing('department_targets', [
            'target_name' => 'Foreign Plan KPI',
        ]);
    }

    public function test_invalid_kpi_payload_returns_field_errors_not_sql_errors(): void
    {
        $this->login($this->head);

        $this->postJson('/api/v1/department-head/targets', [
            'target_name' => '',
            'target_value' => 'not-a-number',
            'start_date' => now()->toDateString(),
            'end_date' => now()->subDay()->toDateString(),
        ])->assertStatus(422)
            ->assertJsonValidationErrors(['target_name', 'target_value', 'end_date'])
            ->assertJsonMissingPath('exception');
    }

    public function test_created_kpi_survives_reload_and_can_be_updated_without_losing_its_plan(): void
    {
        $plan = $this->createPlan($this->department);
        $this->login($this->head);

        $created = $this->postJson('/api/v1/department-head/targets', [
            'department_plan_id' => $plan->id,
            'target_name' => 'Stable KPI',
            'target_description' => 'Original description.',
            'target_value' => 50,
            'unit' => 'percent',
            'status' => 'active',
        ])->assertCreated()->json('data');

        // Re-read after the list refresh: the persisted KPI is still there.
        $this->assertContains(
            $created['id'],
            collect($this->getJson('/api/v1/department-head/targets')->assertOk()->json('data'))
                ->pluck('id')
                ->all(),
        );

        $updated = $this->patchJson("/api/v1/department-head/targets/{$created['id']}", [
            'target_name' => 'Stable KPI Updated',
            'target_value' => 75,
            'status' => 'completed',
        ])->assertOk()->json('data');

        $this->assertSame($plan->id, $updated['department_plan_id']);
        $this->assertSame('Stable KPI Updated', $updated['name']);
        $this->assertSame(75.0, (float) $updated['configured_target']);
        $this->assertSame('completed', $updated['stored_status']);
        $this->assertDatabaseHas('department_targets', [
            'id' => $created['id'],
            'department_plan_id' => $plan->id,
            'target_name' => 'Stable KPI Updated',
        ]);

        // Clearing the optional plan is allowed and persists NULL.
        $cleared = $this->patchJson("/api/v1/department-head/targets/{$created['id']}", [
            'department_plan_id' => null,
        ])->assertOk()->json('data');

        $this->assertNull($cleared['department_plan_id']);
        $this->assertDatabaseHas('department_targets', [
            'id' => $created['id'],
            'department_plan_id' => null,
        ]);
    }

    public function test_existing_admin_department_head_and_employee_surfaces_still_work(): void
    {
        $plan = $this->createPlan($this->department);

        $this->login($this->head);
        $target = $this->postJson('/api/v1/department-head/targets', [
            'department_plan_id' => $plan->id,
            'target_name' => 'Smoke Test KPI',
            'target_value' => 100,
            'unit' => 'percent',
        ])->assertCreated()->json('data');

        $task = $this->createTaskFor($target['id'], $this->employee);

        // Department head task surface still returns the created task.
        $this->login($this->head);
        $this->getJson('/api/v1/department-head/tasks')->assertOk();
        $dashboard = $this->getJson('/api/v1/department-head/dashboard')->assertOk()->json('data');
        $targetRow = $this->getJson('/api/v1/department-head/targets')->assertOk()->json('data.0');

        // Dashboard and Dept Targets page must report identical verified numbers.
        $this->assertSame($targetRow['id'], $dashboard['target']['id']);
        $this->assertSame($targetRow['completed'], $dashboard['target']['completed']);
        $this->assertSame($targetRow['progress_percent'], $dashboard['target']['progress_percent']);

        // Employee task + dashboard surfaces still work with the target chain.
        $this->login($this->employeeUser);
        $this->getJson('/api/v1/employee/tasks')->assertOk();
        $this->getJson('/api/v1/employee/dashboard')->assertOk();

        // Admin can read the department KPI through the department-head surface.
        $adminRole = RoleModel::query()->where('name', Role::Admin->value)->firstOrFail();
        $admin = User::factory()->create(['role_id' => $adminRole->id]);
        $this->login($admin);
        $this->getJson('/api/v1/department-head/targets?department_id='.$this->department->id)
            ->assertOk();

        // HR is not allowed into department-head planning.
        $hrRole = RoleModel::query()->where('name', Role::Hr->value)->firstOrFail();
        $hr = User::factory()->create(['role_id' => $hrRole->id]);
        $this->login($hr);
        $this->getJson('/api/v1/department-head/targets')->assertForbidden();

        $this->assertSame($task->id, Task::query()->findOrFail($task->id)->id);
    }
}
