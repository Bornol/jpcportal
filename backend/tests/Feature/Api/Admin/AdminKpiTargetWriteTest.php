<?php

namespace Tests\Feature\Api\Admin;

use App\Enums\Role;
use App\Models\AcademicYear;
use App\Models\AnnualPlan;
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
 * Admin institutional KPI target create/edit contract.
 *
 * Pinned:
 *  1. Only admins may write; the write routes carry `targets.create` /
 *     `targets.update` on top of the admin route group.
 *  2. The admin form's department/academic-year/head inputs are resolved into
 *     the real `employee_targets` foreign keys without duplicating tables.
 *  3. Created rows are actual MySQL rows, appear under the matching department
 *     and academic-year filters, and survive a follow-up read.
 *  4. Validation enforces a positive target value and a valid head assignment.
 */
class AdminKpiTargetWriteTest extends TestCase
{
    use CreatesUsers;
    use RefreshDatabase;

    private User $admin;

    private Department $department;

    private AcademicYear $academicYear;

    private Employee $head;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed([RolePermissionSeeder::class]);
        $this->admin = $this->adminUser();
        $this->loginAs($this->admin);

        $this->department = Department::factory()->create(['name' => 'College of Information Technology']);
        $this->academicYear = AcademicYear::factory()->create([
            'name' => '2026-2027',
            'start_date' => '2026-06-01',
            'end_date' => '2027-05-31',
            'status' => 'active',
        ]);

        $headUser = $this->roleUser(Role::DepartmentHead);
        $this->head = Employee::factory()->create([
            'user_id' => $headUser->id,
            'department_id' => $this->department->id,
            'first_name' => 'JPC',
            'last_name' => 'Department Head',
        ]);

        DepartmentHead::create([
            'department_id' => $this->department->id,
            'employee_id' => $this->head->id,
            'start_date' => '2026-06-01',
            'end_date' => null,
            'is_current' => true,
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function payload(array $overrides = []): array
    {
        return array_merge([
            'title' => 'Submit monthly investigation reports on time',
            'description' => 'All investigation reports must be submitted by the monthly deadline.',
            'department_id' => $this->department->id,
            'academic_year_id' => $this->academicYear->id,
            'target_value' => 12,
            'target_unit' => 'reports',
            'start_date' => '2026-06-01',
            'end_date' => '2027-05-31',
            'department_head_id' => $this->head->id,
        ], $overrides);
    }

    public function test_admin_can_create_a_kpi_target_that_persists_and_appears_under_its_filters(): void
    {
        $response = $this->postJson('/api/v1/admin/kpi-targets', $this->payload())
            ->assertCreated()
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.kpi', 'Submit monthly investigation reports on time')
            ->assertJsonPath('data.department_id', $this->department->id)
            ->assertJsonPath('data.academic_year_id', $this->academicYear->id)
            ->assertJsonPath('data.employee_id', $this->head->id);

        $targetId = $response->json('data.id');

        $this->assertDatabaseHas('employee_targets', [
            'id' => $targetId,
            'employee_id' => $this->head->id,
            'title' => 'Submit monthly investigation reports on time',
            'target_unit' => 'reports',
        ]);

        $target = EmployeeTarget::findOrFail($targetId);
        $this->assertSame(12.0, (float) $target->target_value);

        // The row is anchored to the existing annual-plans table; a plan is
        // resolved (or created) for the chosen department + academic year.
        $plan = AnnualPlan::findOrFail($target->annual_plan_id);
        $this->assertSame($this->department->id, $plan->department_id);
        $this->assertSame($this->academicYear->id, $plan->academic_year_id);

        // Re-reading the register with the exact form filters returns the row.
        $this->getJson('/api/v1/admin/kpi-targets?department_id='.$this->department->id.'&academic_year_id='.$this->academicYear->id)
            ->assertOk()
            ->assertJsonPath('data.summary.total_kpis', 1)
            ->assertJsonPath('data.items.0.id', $targetId)
            ->assertJsonPath('data.items.0.department_name', 'College of Information Technology')
            ->assertJsonPath('data.items.0.academic_year_name', '2026-2027');

        $this->getJson('/api/v1/admin/kpi-targets/'.$targetId)
            ->assertOk()
            ->assertJsonPath('data.kpi', 'Submit monthly investigation reports on time');
    }

    public function test_repeated_creation_reuses_the_department_academic_year_plan(): void
    {
        $this->postJson('/api/v1/admin/kpi-targets', $this->payload())->assertCreated();
        $this->postJson('/api/v1/admin/kpi-targets', $this->payload(['title' => 'Second institutional KPI']))->assertCreated();

        $this->assertSame(1, AnnualPlan::query()
            ->where('department_id', $this->department->id)
            ->where('academic_year_id', $this->academicYear->id)
            ->count());
        $this->assertSame(2, EmployeeTarget::count());
    }

    public function test_target_value_must_be_greater_than_zero(): void
    {
        $this->postJson('/api/v1/admin/kpi-targets', $this->payload(['target_value' => 0]))
            ->assertUnprocessable()
            ->assertJsonValidationErrors('target_value');

        $this->postJson('/api/v1/admin/kpi-targets', $this->payload(['target_value' => -5]))
            ->assertUnprocessable()
            ->assertJsonValidationErrors('target_value');

        $this->assertSame(0, EmployeeTarget::count());
    }

    public function test_required_fields_and_date_order_are_enforced(): void
    {
        $this->postJson('/api/v1/admin/kpi-targets', [])
            ->assertUnprocessable()
            ->assertJsonValidationErrors([
                'title', 'department_id', 'academic_year_id', 'target_value',
                'target_unit', 'start_date', 'end_date', 'department_head_id',
            ]);

        $this->postJson('/api/v1/admin/kpi-targets', $this->payload([
            'start_date' => '2026-06-01',
            'end_date' => '2026-01-01',
        ]))->assertUnprocessable()->assertJsonValidationErrors('end_date');
    }

    public function test_responsible_head_must_belong_to_the_selected_department(): void
    {
        $otherDepartment = Department::factory()->create();
        $otherHead = Employee::factory()->create(['department_id' => $otherDepartment->id]);

        DepartmentHead::create([
            'department_id' => $otherDepartment->id,
            'employee_id' => $otherHead->id,
            'start_date' => '2026-06-01',
            'end_date' => null,
            'is_current' => true,
        ]);

        $this->postJson('/api/v1/admin/kpi-targets', $this->payload([
            'department_head_id' => $otherHead->id,
        ]))->assertUnprocessable()->assertJsonValidationErrors('department_head_id');

        $this->assertSame(0, EmployeeTarget::count());
    }

    public function test_admin_can_edit_a_kpi_target(): void
    {
        $id = $this->postJson('/api/v1/admin/kpi-targets', $this->payload())->assertCreated()->json('data.id');

        $this->putJson('/api/v1/admin/kpi-targets/'.$id, $this->payload([
            'title' => 'Updated institutional KPI',
            'target_value' => 24,
            'target_unit' => 'reports per quarter',
            'end_date' => '2027-03-31',
        ]))->assertOk()
            ->assertJsonPath('data.kpi', 'Updated institutional KPI')
            ->assertJsonPath('data.target', 24);

        $this->assertDatabaseHas('employee_targets', [
            'id' => $id,
            'title' => 'Updated institutional KPI',
            'target_unit' => 'reports per quarter',
        ]);
    }

    public function test_non_admin_roles_cannot_create_or_edit_kpi_targets(): void
    {
        $id = EmployeeTarget::factory()->create([
            'employee_id' => $this->head->id,
            'annual_plan_id' => AnnualPlan::factory()->create()->id,
        ])->id;

        $this->app['auth']->forgetGuards();
        $this->loginAs($this->roleUser(Role::Employee));

        $this->postJson('/api/v1/admin/kpi-targets', $this->payload())->assertForbidden();
        $this->putJson('/api/v1/admin/kpi-targets/'.$id, $this->payload())->assertForbidden();
    }

    public function test_unauthenticated_requests_are_rejected(): void
    {
        $this->app['auth']->forgetGuards();

        $this->postJson('/api/v1/admin/kpi-targets', $this->payload())->assertUnauthorized();
        $this->putJson('/api/v1/admin/kpi-targets/1', $this->payload())->assertUnauthorized();
    }
}
