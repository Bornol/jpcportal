<?php

namespace Tests\Feature\Api\V1\Targets;

use App\Enums\Role;
use App\Models\AcademicYear;
use App\Models\Department;
use App\Models\DepartmentHead;
use App\Models\Employee;
use App\Models\EmployeeTarget;
use App\Models\User;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\CreatesUsers;
use Tests\TestCase;

/**
 * The unified KPI Target Register is one `employee_targets` row set, not one
 * table per portal. This suite pins both halves of that contract:
 *
 *  1. A target created through the Admin form is returned by Admin, HR,
 *     Department Head, Planning and Employee reads with the same id/title.
 *  2. Role and ownership guards still refuse cross-portal, cross-department and
 *     cross-employee access, and Employees cannot edit/delete official rows.
 */
class UnifiedKpiTargetRegisterTest extends TestCase
{
    use CreatesUsers;
    use RefreshDatabase;

    private const TITLE = 'Submit monthly institutional KPI evidence';

    private User $admin;

    private User $hr;

    private User $employeeUser;

    private Employee $employee;

    private User $otherEmployeeUser;

    private Employee $otherEmployee;

    private User $departmentHeadUser;

    private User $otherDepartmentHeadUser;

    private Department $department;

    private Department $otherDepartment;

    private AcademicYear $academicYear;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed([RolePermissionSeeder::class]);

        $this->admin = $this->adminUser();
        $this->hr = $this->hrUser();

        $this->department = Department::factory()->create(['name' => 'College of Education']);
        $this->otherDepartment = Department::factory()->create(['name' => 'College of Business']);
        $this->academicYear = AcademicYear::factory()->create([
            'name' => '2026-2027',
            'start_date' => '2026-06-01',
            'end_date' => '2027-05-31',
            'status' => 'active',
        ]);

        // The Admin KPI form stores the institutional target against the
        // currently responsible department head's employee row. That employee
        // also has a login so the Employee portal can be exercised on the very
        // same target.
        $this->employeeUser = $this->roleUser(Role::Employee);
        $this->employee = $this->employeeUser($this->department, $this->employeeUser);

        DepartmentHead::create([
            'department_id' => $this->department->id,
            'employee_id' => $this->employee->id,
            'start_date' => '2026-06-01',
            'end_date' => null,
            'is_current' => true,
        ]);

        $this->otherEmployeeUser = $this->roleUser(Role::Employee);
        $this->otherEmployee = $this->employeeUser($this->department, $this->otherEmployeeUser);

        $this->departmentHeadUser = $this->departmentHeadUser($this->department);
        $this->otherDepartmentHeadUser = $this->departmentHeadUser($this->otherDepartment);
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function adminPayload(array $overrides = []): array
    {
        return array_merge([
            'title' => self::TITLE,
            'description' => 'One canonical KPI row shared by every authorized portal.',
            'department_id' => $this->department->id,
            'academic_year_id' => $this->academicYear->id,
            'target_value' => 12,
            'target_unit' => 'reports',
            'start_date' => '2026-06-01',
            'end_date' => '2027-05-31',
            'department_head_id' => $this->employee->id,
        ], $overrides);
    }

    private function login(User $user): void
    {
        $this->app['auth']->forgetGuards();
        $this->loginAs($user);
    }

    public function test_one_admin_created_employee_target_is_returned_by_every_authorized_register(): void
    {
        $this->login($this->admin);

        $targetId = $this->postJson('/api/v1/admin/kpi-targets', $this->adminPayload())
            ->assertCreated()
            ->assertJsonPath('data.kpi', self::TITLE)
            ->json('data.id');

        $this->assertDatabaseHas('employee_targets', [
            'id' => $targetId,
            'employee_id' => $this->employee->id,
            'title' => self::TITLE,
            'deleted_at' => null,
        ]);

        // Admin register.
        $this->getJson('/api/v1/admin/kpi-targets')
            ->assertOk()
            ->assertJsonPath('data.items.0.id', $targetId)
            ->assertJsonPath('data.items.0.kpi', self::TITLE);

        // Planning overview reads the same table directly.
        $planning = $this->getJson('/api/v1/planning')
            ->assertOk()
            ->json('data.employee_targets');
        $this->assertSame($targetId, $planning[0]['id']);
        $this->assertSame(self::TITLE, $planning[0]['title']);

        // HR register.
        $this->getJson('/api/v1/hr/targets')
            ->assertOk()
            ->assertJsonPath('data.items.0.id', $targetId)
            ->assertJsonPath('data.items.0.kpi', self::TITLE);

        // Department Head register, scoped to the same department.
        $this->getJson('/api/v1/department-head/kpi-targets')
            ->assertOk()
            ->assertJsonPath('data.items.0.id', $targetId)
            ->assertJsonPath('data.items.0.kpi', self::TITLE);

        // Employee workspace: the assigned employee sees the same row id.
        $this->login($this->employeeUser);
        $this->getJson('/api/v1/employee/targets')
            ->assertOk()
            ->assertJsonPath('data.items.0.id', $targetId)
            ->assertJsonPath('data.items.0.title', self::TITLE);
        $this->getJson("/api/v1/employee/targets/{$targetId}")
            ->assertOk()
            ->assertJsonPath('data.target.id', $targetId)
            ->assertJsonPath('data.target.title', self::TITLE);
    }

    public function test_role_boundaries_refuse_cross_portal_access_and_employee_writes(): void
    {
        $target = EmployeeTarget::factory()->create([
            'employee_id' => $this->employee->id,
            'title' => self::TITLE,
        ]);

        // Employee cannot reach management registers or write the official row.
        $this->login($this->employeeUser);
        $this->getJson('/api/v1/department-head/kpi-targets')->assertForbidden();
        $this->getJson('/api/v1/hr/targets')->assertForbidden();
        $this->getJson('/api/v1/admin/kpi-targets')->assertForbidden();
        $this->putJson("/api/v1/admin/kpi-targets/{$target->id}", [])->assertForbidden();
        $this->deleteJson("/api/v1/hr/targets/{$target->id}")->assertForbidden();
        // The employee surface deliberately has no route to mutate/delete the
        // official target itself; only its own breakdowns/notes/requests.
        $this->putJson("/api/v1/employee/targets/{$target->id}", [])->assertStatus(405);
        $this->deleteJson("/api/v1/employee/targets/{$target->id}")->assertStatus(405);

        // Department Head cannot use HR/Admin registers or Admin writes; their
        // own KPI register has read routes only.
        $this->login($this->departmentHeadUser);
        $this->getJson('/api/v1/hr/targets')->assertForbidden();
        $this->getJson('/api/v1/admin/kpi-targets')->assertForbidden();
        $this->postJson('/api/v1/admin/kpi-targets', [])->assertForbidden();
        $this->putJson("/api/v1/admin/kpi-targets/{$target->id}", [])->assertForbidden();
        $this->postJson('/api/v1/department-head/kpi-targets', [])->assertStatus(405);
        $this->deleteJson("/api/v1/department-head/kpi-targets/{$target->id}")->assertStatus(405);

        // HR cannot use the Admin or Department Head registers.
        $this->login($this->hr);
        $this->getJson('/api/v1/admin/kpi-targets')->assertForbidden();
        $this->getJson('/api/v1/department-head/kpi-targets')->assertForbidden();

        // A department filter supplied by another head cannot widen the scope.
        $this->login($this->otherDepartmentHeadUser);
        $this->getJson('/api/v1/department-head/kpi-targets?department_id='.$this->department->id)
            ->assertOk()
            ->assertJsonCount(0, 'data.items')
            ->assertJsonPath('data.meta.total', 0);

        $this->assertDatabaseHas('employee_targets', [
            'id' => $target->id,
            'title' => self::TITLE,
            'deleted_at' => null,
        ]);
    }

    public function test_employee_cannot_read_or_mutate_another_employees_target_subresources(): void
    {
        $target = EmployeeTarget::factory()->create([
            'employee_id' => $this->employee->id,
            'title' => self::TITLE,
        ]);

        $this->login($this->otherEmployeeUser);

        $this->getJson("/api/v1/employee/targets/{$target->id}")->assertNotFound();
        $this->getJson("/api/v1/employee/targets/{$target->id}/breakdowns")->assertNotFound();
        $this->getJson("/api/v1/employee/targets/{$target->id}/notes")->assertNotFound();
        $this->postJson("/api/v1/employee/targets/{$target->id}/notes", ['body' => 'Not my target'])
            ->assertNotFound();

        $this->login($this->employeeUser);
        $this->getJson("/api/v1/employee/targets/{$target->id}")
            ->assertOk()
            ->assertJsonPath('data.target.id', $target->id);
    }
}
