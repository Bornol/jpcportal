<?php

namespace Tests\Feature\Api\V1\Performance;

use App\Models\AcademicYear;
use App\Models\AnnualPlan;
use App\Models\Department;
use App\Models\Employee;
use App\Models\EmployeeBadge;
use App\Models\EmployeePerformanceRecord;
use App\Models\EmployeeTarget;
use App\Models\EmployeeTargetBreakdown;
use App\Models\PerformancePeriod;
use App\Models\Position;
use App\Models\Report;
use App\Models\Role;
use App\Models\Task;
use App\Models\TaskAssignment;
use App\Models\TaskSubmission;
use App\Models\User;
use App\Services\Performance\PerformanceSnapshotService;
use Database\Seeders\BadgeSeeder;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class PerformanceCalculationTest extends TestCase
{
    use RefreshDatabase;

    protected User $admin;

    protected User $deptHead;

    protected User $employeeUser;

    protected User $otherEmployeeUser;

    protected Employee $employee;

    protected Employee $otherEmployee;

    protected Department $department;

    protected AcademicYear $academicYear;

    protected AnnualPlan $annualPlan;

    protected PerformancePeriod $period;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolePermissionSeeder::class);
        $this->seed(BadgeSeeder::class);

        $adminRole = Role::where('name', 'admin')->firstOrFail();
        $deptHeadRole = Role::where('name', 'department_head')->firstOrFail();
        $employeeRole = Role::where('name', 'employee')->firstOrFail();

        $this->department = Department::create([
            'name' => 'College of Computer Studies',
            'code' => 'CCS',
            'status' => 'active',
        ]);

        $position = Position::create([
            'department_id' => $this->department->id,
            'name' => 'Instructor I',
            'code' => 'INST-1',
        ]);

        $this->academicYear = AcademicYear::create([
            'name' => 'AY 2026-2027',
            'code' => 'AY2026-2027',
            'start_date' => '2026-08-01',
            'end_date' => '2027-05-31',
            'status' => 'active',
        ]);

        $this->annualPlan = AnnualPlan::create([
            'academic_year_id' => $this->academicYear->id,
            'department_id' => $this->department->id,
            'title' => 'CCS Annual Plan 2026-2027',
            'status' => 'approved',
            'start_date' => '2026-08-01',
            'end_date' => '2027-05-31',
        ]);

        $this->admin = User::factory()->create(['role_id' => $adminRole->id]);
        $this->deptHead = User::factory()->create(['role_id' => $deptHeadRole->id]);

        $this->employeeUser = User::factory()->create(['role_id' => $employeeRole->id]);
        $this->employee = Employee::create([
            'user_id' => $this->employeeUser->id,
            'department_id' => $this->department->id,
            'position_id' => $position->id,
            'employee_number' => 'EMP-TEST-001',
            'first_name' => 'Teacher',
            'last_name' => 'One',
            'email' => $this->employeeUser->email,
            'status' => 'active',
            'date_hired' => '2025-01-01',
        ]);

        $this->otherEmployeeUser = User::factory()->create(['role_id' => $employeeRole->id]);
        $this->otherEmployee = Employee::create([
            'user_id' => $this->otherEmployeeUser->id,
            'department_id' => $this->department->id,
            'position_id' => $position->id,
            'employee_number' => 'EMP-TEST-002',
            'first_name' => 'Teacher',
            'last_name' => 'Two',
            'email' => $this->otherEmployeeUser->email,
            'status' => 'active',
            'date_hired' => '2025-01-01',
        ]);

        $this->period = PerformancePeriod::findOrCreateMonthly(2026, 8);
    }

    /**
     * Test Case 1: Critical mathematical test case (Section 57).
     * 10 assigned tasks, 9 completed (90%)
     * 10 expected reports, 10 submitted (100%)
     * 8 on-time (80%)
     * 9 approved (90%)
     * 90% target achievement
     *
     * Expected score: (90 * 0.30) + (100 * 0.20) + (80 * 0.20) + (90 * 0.15) + (90 * 0.15)
     *               = 27 + 20 + 16 + 13.5 + 13.5 = 90.00%
     * Expected rating: Excellent
     */
    public function test_critical_performance_calculation_formula_and_weights(): void
    {
        $startDate = Carbon::create(2026, 8, 1)->startOfDay();
        $dueDate = Carbon::create(2026, 8, 20)->endOfDay();

        // 1. Create 10 Tasks and Assignments (9 completed, 1 pending)
        for ($i = 1; $i <= 10; $i++) {
            $task = Task::create([
                'annual_plan_id' => $this->annualPlan->id,
                'department_id' => $this->department->id,
                'created_by' => $this->admin->id,
                'title' => "Task {$i}",
                'due_date' => $dueDate,
                'status' => $i <= 9 ? 'completed' : 'in_progress',
            ]);

            $assignment = TaskAssignment::create([
                'task_id' => $task->id,
                'employee_id' => $this->employee->id,
                'assigned_by' => $this->admin->id,
                'assigned_at' => $startDate,
                'due_date' => $dueDate,
                'status' => $i <= 9 ? 'completed' : 'in_progress',
                'progress_percentage' => $i <= 9 ? 100 : 50,
                'completed_at' => $i <= 9 ? $startDate->copy()->addDays(5) : null,
            ]);

            // 2. Create 10 Reports: 8 on-time (submitted before due), 2 late (submitted after due)
            // 9 approved, 1 rejected
            $isLate = ($i > 8);
            $submittedAt = $isLate ? $dueDate->copy()->addDays(2) : $dueDate->copy()->subDays(2);
            $status = ($i <= 9) ? 'approved' : 'rejected';

            Report::create([
                'task_id' => $task->id,
                'employee_id' => $this->employee->id,
                'title' => "Report {$i}",
                'content' => "Content for report {$i}",
                'status' => $status,
                'is_late' => $isLate,
                'version' => 1,
                'submitted_at' => $submittedAt,
                'approved_at' => $status === 'approved' ? $submittedAt->copy()->addDay() : null,
                'rejected_at' => $status === 'rejected' ? $submittedAt->copy()->addDay() : null,
            ]);
        }

        // 3. Create 10 Targets (9 completed, 1 in_progress => 90% achievement)
        for ($j = 1; $j <= 10; $j++) {
            EmployeeTarget::create([
                'annual_plan_id' => $this->annualPlan->id,
                'employee_id' => $this->employee->id,
                'title' => "Target {$j}",
                'target_value' => 100.00,
                'status' => $j <= 9 ? 'completed' : 'in_progress',
                'created_at' => $startDate,
            ]);
        }

        // Calculate
        $snapshotService = app(PerformanceSnapshotService::class);
        $record = $snapshotService->calculateEmployeePerformance($this->employee, $this->period);

        $this->assertEquals(90.00, (float) $record->completion_rate);
        $this->assertEquals(100.00, (float) $record->report_completion_rate);
        $this->assertEquals(80.00, (float) $record->on_time_rate);
        $this->assertEquals(90.00, (float) $record->approval_rate);
        $this->assertEquals(90.00, (float) $record->target_achievement_rate);
        $this->assertEquals(90.00, (float) $record->productivity_score);
        $this->assertEquals('Excellent', $record->rating?->value ?? (string) $record->rating);

        $this->assertCount(5, $record->breakdowns);
        $taskBreakdown = $record->breakdowns->firstWhere('metric_key', 'task_completion');
        $this->assertEquals(27.00, (float) $taskBreakdown->weighted_value);
        $reportBreakdown = $record->breakdowns->firstWhere('metric_key', 'report_completion');
        $this->assertEquals(20.00, (float) $reportBreakdown->weighted_value);
        $onTimeBreakdown = $record->breakdowns->firstWhere('metric_key', 'on_time_submission');
        $this->assertEquals(16.00, (float) $onTimeBreakdown->weighted_value);
        $approvalBreakdown = $record->breakdowns->firstWhere('metric_key', 'report_approval');
        $this->assertEquals(13.50, (float) $approvalBreakdown->weighted_value);
        $targetBreakdown = $record->breakdowns->firstWhere('metric_key', 'target_achievement');
        $this->assertEquals(13.50, (float) $targetBreakdown->weighted_value);
    }

    /**
     * Test Case 2: Zero-division handling.
     */
    public function test_zero_division_returns_safe_defaults(): void
    {
        $snapshotService = app(PerformanceSnapshotService::class);
        $record = $snapshotService->calculateEmployeePerformance($this->otherEmployee, $this->period);

        $this->assertEquals(0.00, (float) $record->completion_rate);
        $this->assertEquals(0.00, (float) $record->report_completion_rate);
        $this->assertEquals(0.00, (float) $record->on_time_rate);
        $this->assertEquals(0.00, (float) $record->approval_rate);
        $this->assertEquals(0.00, (float) $record->target_achievement_rate);
        $this->assertEquals(0.00, (float) $record->productivity_score);
        $this->assertEquals('Unsatisfactory', $record->rating?->value ?? (string) $record->rating);
        $this->assertFalse(is_nan((float) $record->productivity_score));
    }

    /**
     * Test Case 3: Historical integrity.
     */
    public function test_historical_performance_record_preserves_its_score(): void
    {
        $julyPeriod = PerformancePeriod::findOrCreateMonthly(2026, 7);

        // Create July record with 82% score (verdict fields are computed by the
        // snapshot service, so forceFill is used to seed the historical fixture)
        $julyRecord = EmployeePerformanceRecord::forceCreate([
            'employee_id' => $this->employee->id,
            'academic_year_id' => $this->academicYear->id,
            'performance_period_id' => $julyPeriod->id,
            'period_type' => 'monthly',
            'period_start' => '2026-07-01',
            'period_end' => '2026-07-31',
            'completion_rate' => 82.00,
            'productivity_score' => 82.00,
            'rating' => 'Very Good',
            'calculation_version' => 'v1.0',
        ]);

        // Add August data and calculate August
        $snapshotService = app(PerformanceSnapshotService::class);
        $augustRecord = $snapshotService->calculateEmployeePerformance($this->employee, $this->period);

        // Verify July is unchanged
        $julyRecordFresh = EmployeePerformanceRecord::find($julyRecord->id);
        $this->assertEquals(82.00, (float) $julyRecordFresh->productivity_score);
        $this->assertEquals('Very Good', $julyRecordFresh->rating?->value ?? (string) $julyRecordFresh->rating);
    }

    /**
     * Test Case 4: API endpoints and RBAC security.
     */
    public function test_employee_can_fetch_own_performance_but_not_others(): void
    {
        $snapshotService = app(PerformanceSnapshotService::class);
        $snapshotService->calculateEmployeePerformance($this->employee, $this->period);
        $snapshotService->calculateEmployeePerformance($this->otherEmployee, $this->period);

        // 1. Employee fetches own performance
        Sanctum::actingAs($this->employeeUser);
        $response = $this->getJson('/api/v1/performance/me?year=2026&month=8');
        $response->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.employee.id', $this->employee->id);

        // 2. Employee cannot fetch other employee's performance
        $responseOther = $this->getJson("/api/v1/performance/employees/{$this->otherEmployee->id}?year=2026&month=8");
        $responseOther->assertForbidden();

        // 3. Admin can fetch other employee's performance
        Sanctum::actingAs($this->admin);
        $responseAdmin = $this->getJson("/api/v1/performance/employees/{$this->otherEmployee->id}?year=2026&month=8");
        $responseAdmin->assertOk()
            ->assertJsonPath('success', true);
    }

    /**
     * Test Case 5: Leaderboard and duplicate badge prevention.
     */
    public function test_rankings_and_badge_deduplication(): void
    {
        $snapshotService = app(PerformanceSnapshotService::class);
        $result = $snapshotService->calculateMonthlyPeriod(2026, 8);

        $this->assertGreaterThanOrEqual(1, $result['processed_employees']);

        // Check rankings API
        Sanctum::actingAs($this->admin);
        $response = $this->getJson('/api/v1/performance/rankings?year=2026&month=8');
        $response->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonStructure(['data' => ['period', 'total', 'rankings']]);

        // Verify badge deduplication: running calculation again does not duplicate badges
        $badgesBefore = EmployeeBadge::where('employee_id', $this->employee->id)->count();
        $snapshotService->calculateMonthlyPeriod(2026, 8);
        $badgesAfter = EmployeeBadge::where('employee_id', $this->employee->id)->count();

        $this->assertEquals($badgesBefore, $badgesAfter);
    }

    /**
     * Test Case 6: the personal dashboard contract, period filtering and
     * honest trend/history semantics.
     */
    public function test_my_performance_endpoint_returns_contract_and_filters_the_selected_period(): void
    {
        $august = PerformancePeriod::findOrCreateMonthly(2026, 8);
        $september = PerformancePeriod::findOrCreateMonthly(2026, 9);

        $this->seedPerformanceRecord($this->employee, $august, 70.00, [
            'total_tasks' => 4,
            'completed_tasks' => 3,
            'expected_reports' => 2,
            'submitted_reports' => 1,
            'total_target_val' => 10,
        ]);
        $this->seedPerformanceRecord($this->employee, $september, 90.00, [
            'total_tasks' => 5,
            'completed_tasks' => 5,
            'expected_reports' => 2,
            'submitted_reports' => 2,
            'total_target_val' => 10,
        ]);

        Sanctum::actingAs($this->employeeUser);
        $response = $this->getJson('/api/v1/performance/me?year=2026&month=9');

        $response->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.employee.id', $this->employee->id)
            ->assertJsonPath('data.period.year', 2026)
            ->assertJsonPath('data.period.month', 9)
            ->assertJsonPath('data.productivity_score', 90)
            ->assertJsonPath('data.has_activity', true)
            ->assertJsonStructure([
                'data' => [
                    'period' => ['id', 'name', 'year', 'month', 'start_date', 'end_date'],
                    'employee' => ['id', 'name', 'department', 'position'],
                    'kpis' => [
                        'task_completion_rate',
                        'report_completion_rate',
                        'on_time_submission_rate',
                        'approval_rate',
                        'target_achievement_rate',
                    ],
                    'productivity_score',
                    'rating',
                    'rating_color',
                    'calculation_version',
                    'breakdowns',
                    'metadata',
                    'has_activity',
                    'badges',
                    'history',
                ],
            ]);

        // The trend only contains evaluated months (Aug & Sep), never a
        // fabricated zero for the unevaluated months before them.
        $response->assertJsonCount(2, 'data.history')
            ->assertJsonPath('data.history.0.month', 8)
            ->assertJsonPath('data.history.1.month', 9);
    }

    /**
     * Test Case 7: /performance/me is scoped to the authenticated employee and
     * reports an empty period without inventing activity.
     */
    public function test_my_performance_is_isolated_per_employee_and_reports_empty_activity(): void
    {
        $september = PerformancePeriod::findOrCreateMonthly(2026, 9);

        $this->seedPerformanceRecord($this->employee, $september, 90.00, [
            'total_tasks' => 5,
            'completed_tasks' => 5,
        ]);
        $this->seedPerformanceRecord($this->otherEmployee, $september, 0.00, [
            'total_tasks' => 0,
            'completed_tasks' => 0,
            'expected_reports' => 0,
            'submitted_reports' => 0,
            'total_target_val' => 0,
        ]);

        Sanctum::actingAs($this->employeeUser);
        $this->getJson('/api/v1/performance/me?year=2026&month=9')
            ->assertOk()
            ->assertJsonPath('data.employee.id', $this->employee->id)
            ->assertJsonPath('data.productivity_score', 90)
            ->assertJsonPath('data.has_activity', true);

        Sanctum::actingAs($this->otherEmployeeUser);
        $this->getJson('/api/v1/performance/me?year=2026&month=9')
            ->assertOk()
            ->assertJsonPath('data.employee.id', $this->otherEmployee->id)
            ->assertJsonPath('data.productivity_score', 0)
            ->assertJsonPath('data.has_activity', false)
            ->assertJsonCount(0, 'data.badges');
    }

    /**
     * A stored snapshot that predates real task progress must be refreshed on
     * the next read, while leaving every other historical record untouched.
     */
    public function test_my_performance_refreshes_a_stale_snapshot_after_task_evidence_changes(): void
    {
        $due = Carbon::create(2026, 8, 20, 17, 0, 0);

        $task = Task::create([
            'annual_plan_id' => $this->annualPlan->id,
            'department_id' => $this->department->id,
            'created_by' => $this->admin->id,
            'title' => 'Prepare examination materials',
            'due_date' => $due,
            'status' => 'in_progress',
        ]);

        $assignment = TaskAssignment::create([
            'task_id' => $task->id,
            'employee_id' => $this->employee->id,
            'assigned_by' => $this->admin->id,
            'assigned_at' => Carbon::create(2026, 8, 1),
            'due_date' => $due,
            'status' => 'in_progress',
            'progress_percentage' => 0,
        ]);

        $snapshotService = app(PerformanceSnapshotService::class);
        $stale = $snapshotService->calculateEmployeePerformance($this->employee, $this->period);
        $this->assertEquals(0.00, (float) $stale->completion_rate);

        // The employee genuinely submits and the reviewer approves afterwards.
        TaskSubmission::create([
            'task_id' => $task->id,
            'task_assignment_id' => $assignment->id,
            'submitted_by' => $this->employeeUser->id,
            'method' => 'upload',
            'version' => 1,
            'submitted_at' => Carbon::create(2026, 8, 18, 9, 0, 0),
        ]);

        $assignment->update([
            'status' => 'completed',
            'progress_percentage' => 100,
            'completed_at' => Carbon::create(2026, 8, 19, 10, 0, 0),
        ]);
        $task->update([
            'status' => 'completed',
            'completed_at' => Carbon::create(2026, 8, 19, 10, 0, 0),
        ]);

        Sanctum::actingAs($this->employeeUser);
        $this->getJson('/api/v1/performance/me?year=2026&month=8')
            ->assertOk()
            ->assertJsonPath('data.kpis.task_completion_rate', 100)
            ->assertJsonPath('data.kpis.on_time_submission_rate', 100)
            // 100*0.30 + 0*0.20 + 100*0.20 + 0*0.15 + 0*0.15 = 50
            ->assertJsonPath('data.productivity_score', 50);
    }

    /**
     * progress_percentage = 100 while the assignment is still `submitted` is
     * not proof of completion; only completed/approved assignments count.
     */
    public function test_full_progress_but_unapproved_task_is_not_counted_as_completed(): void
    {
        $due = Carbon::create(2026, 8, 20, 17, 0, 0);

        $task = Task::create([
            'annual_plan_id' => $this->annualPlan->id,
            'department_id' => $this->department->id,
            'created_by' => $this->admin->id,
            'title' => 'Submitted but not approved',
            'due_date' => $due,
            'status' => 'submitted',
        ]);

        TaskAssignment::create([
            'task_id' => $task->id,
            'employee_id' => $this->employee->id,
            'assigned_by' => $this->admin->id,
            'assigned_at' => Carbon::create(2026, 8, 1),
            'due_date' => $due,
            'status' => 'submitted',
            'progress_percentage' => 100,
            'completed_at' => null,
        ]);

        $record = app(PerformanceSnapshotService::class)
            ->calculateEmployeePerformance($this->employee, $this->period);

        $this->assertEquals(0.00, (float) $record->completion_rate);
        $this->assertEquals(1, (int) $record->metadata['total_tasks']);
        $this->assertEquals(0, (int) $record->metadata['completed_tasks']);
    }

    /**
     * On-time is derived from the real submission timestamp against the
     * effective deadline, so a late submission is not counted as on time.
     */
    public function test_on_time_rate_uses_actual_submission_timestamps(): void
    {
        foreach ([['on-time', Carbon::create(2026, 8, 18, 9)], ['late', Carbon::create(2026, 8, 25, 9)]] as [$label, $submittedAt]) {
            $due = Carbon::create(2026, 8, 20, 17, 0, 0);

            $task = Task::create([
                'annual_plan_id' => $this->annualPlan->id,
                'department_id' => $this->department->id,
                'created_by' => $this->admin->id,
                'title' => "Task {$label}",
                'due_date' => $due,
            ]);

            $assignment = TaskAssignment::create([
                'task_id' => $task->id,
                'employee_id' => $this->employee->id,
                'assigned_by' => $this->admin->id,
                'assigned_at' => Carbon::create(2026, 8, 1),
                'due_date' => $due,
                'status' => 'submitted',
                'progress_percentage' => 100,
            ]);

            TaskSubmission::create([
                'task_id' => $task->id,
                'task_assignment_id' => $assignment->id,
                'submitted_by' => $this->employeeUser->id,
                'method' => 'upload',
                'version' => 1,
                'submitted_at' => $submittedAt,
            ]);
        }

        $record = app(PerformanceSnapshotService::class)
            ->calculateEmployeePerformance($this->employee, $this->period);

        $this->assertEquals(50.00, (float) $record->on_time_rate);
        $this->assertEquals(1, (int) $record->metadata['on_time_reports']);
        $this->assertEquals(1, (int) $record->metadata['late_reports']);
    }

    /**
     * Only reports explicitly approved count; pending and rejected reports do
     * not contribute to the approval rate.
     */
    public function test_approval_rate_excludes_pending_and_rejected_reports(): void
    {
        $cases = [
            ['approved', 'approved_at', Carbon::create(2026, 8, 12)],
            ['rejected', 'rejected_at', Carbon::create(2026, 8, 12)],
            ['submitted', null, null],
        ];

        foreach ($cases as [$status, $timestampColumn, $timestamp]) {
            $task = Task::create([
                'annual_plan_id' => $this->annualPlan->id,
                'department_id' => $this->department->id,
                'created_by' => $this->admin->id,
                'title' => "Report task {$status}",
                'due_date' => Carbon::create(2026, 8, 20),
            ]);

            Report::create(array_filter([
                'task_id' => $task->id,
                'employee_id' => $this->employee->id,
                'title' => "Report {$status}",
                'content' => 'Content',
                'status' => $status,
                'version' => 1,
                'submitted_at' => Carbon::create(2026, 8, 10),
                'approved_at' => $timestampColumn === 'approved_at' ? $timestamp : null,
                'rejected_at' => $timestampColumn === 'rejected_at' ? $timestamp : null,
            ]));
        }

        $record = app(PerformanceSnapshotService::class)
            ->calculateEmployeePerformance($this->employee, $this->period);

        $this->assertEquals(50.00, (float) $record->approval_rate);
        $this->assertEquals(1, (int) $record->metadata['approved_reports']);
        $this->assertEquals(2, (int) $record->metadata['reviewed_reports']);
    }

    /**
     * Target achievement mirrors canonical target progress: sub-target
     * weighted progress, never "one completed task = one completed KPI".
     */
    public function test_target_achievement_uses_weighted_sub_target_progress(): void
    {
        $target = EmployeeTarget::create([
            'annual_plan_id' => $this->annualPlan->id,
            'employee_id' => $this->employee->id,
            'title' => 'KPI with sub-targets',
            'target_value' => 100.00,
            'status' => 'in_progress',
            'created_at' => Carbon::create(2026, 8, 1),
        ]);

        EmployeeTargetBreakdown::create([
            'employee_target_id' => $target->id,
            'title' => 'Sub-target A',
            'target_value' => 3,
            'progress' => 100,
            'status' => 'completed',
        ]);
        EmployeeTargetBreakdown::create([
            'employee_target_id' => $target->id,
            'title' => 'Sub-target B',
            'target_value' => 1,
            'progress' => 0,
            'status' => 'in_progress',
        ]);

        $record = app(PerformanceSnapshotService::class)
            ->calculateEmployeePerformance($this->employee, $this->period);

        // (100*3 + 0*1) / 4 = 75%
        $this->assertEquals(75.00, (float) $record->target_achievement_rate);
    }

    private function seedPerformanceRecord(
        Employee $employee,
        PerformancePeriod $period,
        float $score,
        array $metadata = [],
    ): EmployeePerformanceRecord {
        return EmployeePerformanceRecord::forceCreate([
            'employee_id' => $employee->id,
            'academic_year_id' => $this->academicYear->id,
            'performance_period_id' => $period->id,
            'period_type' => 'monthly',
            'period_start' => $period->start_date,
            'period_end' => $period->end_date,
            'completion_rate' => 90.00,
            'report_completion_rate' => 80.00,
            'on_time_rate' => 70.00,
            'approval_rate' => 60.00,
            'target_achievement_rate' => 50.00,
            'overall_score' => $score,
            'productivity_score' => $score,
            'rating' => $score >= 80 ? 'Very Good' : ($score >= 70 ? 'Good' : 'Unsatisfactory'),
            'calculation_version' => 'v1.0',
            'breakdown_data' => [
                [
                    'metric_key' => 'task_completion',
                    'metric_label' => 'Task Completion',
                    'raw_value' => 90.00,
                    'weight' => 30,
                    'weighted_value' => 27.00,
                ],
            ],
            'metadata' => $metadata,
            'calculated_at' => now(),
        ]);
    }
}
