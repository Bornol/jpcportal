<?php

namespace Tests\Feature\Api\V1\DepartmentHead;

use App\Enums\Role;
use App\Models\Department;
use App\Models\Employee;
use App\Models\EmployeeTarget;
use App\Models\Role as RoleModel;
use App\Models\User;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Department Heads read the same Admin KPI Target Register rows
 * (`employee_targets`) that the Admin page reads, scoped to employees of their
 * own department. The register is read-only for Department Heads.
 */
class DepartmentKpiTargetRegisterTest extends TestCase
{
    use RefreshDatabase;

    private Department $department;

    private Department $otherDepartment;

    private User $head;

    private Employee $headEmployee;

    private User $otherHead;

    private Employee $employee;

    private Employee $otherEmployee;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed([RolePermissionSeeder::class]);

        $this->department = Department::factory()->create(['name' => 'College of Education']);
        $this->otherDepartment = Department::factory()->create(['name' => 'College of Business']);

        [$this->head, $this->headEmployee] = $this->userWithEmployee(Role::DepartmentHead, $this->department);
        [$this->otherHead] = $this->userWithEmployee(Role::DepartmentHead, $this->otherDepartment);
        $this->employee = Employee::factory()->create([
            'user_id' => null,
            'department_id' => $this->department->id,
        ]);
        $this->otherEmployee = Employee::factory()->create([
            'user_id' => null,
            'department_id' => $this->otherDepartment->id,
        ]);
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

    public function test_department_head_sees_admin_created_kpi_targets_for_their_department_only(): void
    {
        $own = EmployeeTarget::factory()->create([
            'employee_id' => $this->employee->id,
            'title' => 'OWN DEPARTMENT KPI',
            'target_value' => 12,
            'target_unit' => 'reports',
        ]);
        EmployeeTarget::factory()->create([
            'employee_id' => $this->otherEmployee->id,
            'title' => 'OTHER DEPARTMENT KPI',
        ]);

        $this->login($this->head);

        $response = $this->getJson('/api/v1/department-head/kpi-targets')->assertOk();

        $response
            ->assertJsonPath('data.department.id', $this->department->id)
            ->assertJsonPath('data.department.name', 'College of Education')
            ->assertJsonPath('data.meta.total', 1)
            ->assertJsonPath('data.summary.total_kpis', 1)
            ->assertJsonPath('data.items.0.id', $own->id)
            ->assertJsonPath('data.items.0.kpi', 'OWN DEPARTMENT KPI')
            ->assertJsonPath('data.items.0.employee_id', $this->employee->id)
            ->assertJsonPath('data.items.0.department_id', $this->department->id)
            ->assertJsonPath('data.items.0.department_name', 'College of Education')
            ->assertJsonPath('data.items.0.target', 12)
            ->assertJsonPath('data.items.0.target_unit', 'reports')
            ->assertJsonPath('data.items.0.derived_status', 'not_started');

        $this->assertCount(1, $response->json('data.items'));
    }

    public function test_other_department_head_does_not_see_the_same_rows(): void
    {
        EmployeeTarget::factory()->create(['employee_id' => $this->employee->id]);

        $this->login($this->otherHead);

        $this->getJson('/api/v1/department-head/kpi-targets')
            ->assertOk()
            ->assertJsonCount(0, 'data.items')
            ->assertJsonPath('data.meta.total', 0)
            ->assertJsonPath('data.summary.total_kpis', 0);
    }

    public function test_show_is_scoped_to_the_heads_department(): void
    {
        $own = EmployeeTarget::factory()->create(['employee_id' => $this->employee->id]);
        $other = EmployeeTarget::factory()->create(['employee_id' => $this->otherEmployee->id]);

        $this->login($this->head);

        $this->getJson("/api/v1/department-head/kpi-targets/{$own->id}")
            ->assertOk()
            ->assertJsonPath('data.id', $own->id);

        $this->getJson("/api/v1/department-head/kpi-targets/{$other->id}")->assertNotFound();
    }

    public function test_department_head_cannot_use_admin_write_endpoints_for_the_register(): void
    {
        $target = EmployeeTarget::factory()->create(['employee_id' => $this->employee->id]);

        $this->login($this->head);

        // No POST/PUT/DELETE register routes exist for Department Heads.
        $this->postJson('/api/v1/department-head/kpi-targets', [])->assertStatus(405);
        $this->putJson("/api/v1/department-head/kpi-targets/{$target->id}", [])->assertStatus(405);
        $this->deleteJson("/api/v1/department-head/kpi-targets/{$target->id}")->assertStatus(405);

        // The Admin write endpoints remain Admin-only.
        $this->putJson("/api/v1/admin/kpi-targets/{$target->id}", [])->assertForbidden();

        $this->assertDatabaseHas('employee_targets', ['id' => $target->id, 'deleted_at' => null]);
    }

    public function test_admin_can_still_use_the_admin_register(): void
    {
        $roleId = RoleModel::query()->where('name', Role::Admin->value)->firstOrFail()->id;
        $admin = User::factory()->create(['role_id' => $roleId]);

        EmployeeTarget::factory()->create([
            'employee_id' => $this->employee->id,
            'title' => 'ADMIN VISIBLE KPI',
        ]);

        $this->login($admin);

        $this->getJson('/api/v1/admin/kpi-targets')
            ->assertOk()
            ->assertJsonFragment(['kpi' => 'ADMIN VISIBLE KPI']);

        // Admins may also resolve the read-only department-scoped view.
        $this->getJson('/api/v1/department-head/kpi-targets?department_id='.$this->department->id)
            ->assertOk()
            ->assertJsonPath('data.department.id', $this->department->id)
            ->assertJsonFragment(['kpi' => 'ADMIN VISIBLE KPI']);
    }
}
