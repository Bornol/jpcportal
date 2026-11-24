<?php

namespace Tests\Feature\Api\V1\Employee;

use App\Enums\Role;
use App\Models\Department;
use App\Models\Employee;
use App\Models\Report;
use App\Models\Role as RoleModel;
use App\Models\Task;
use App\Models\TaskAssignment;
use App\Models\User;
use App\Services\Reports\EmployeeReportSummaryService;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

/**
 * Employee report creation/submission contract.
 *
 * File attachments are optional: a report that meets the content requirements
 * must be savable and submittable without any uploaded file. The API reports
 * the exact field that failed validation, including task ownership.
 */
class EmployeeReportSubmissionTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    private Employee $employee;

    private Task $task;

    private TaskAssignment $assignment;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolePermissionSeeder::class);
        Queue::fake();

        $this->mock(EmployeeReportSummaryService::class, function ($mock) {
            $mock->shouldReceive('generate')->andReturn([
                'report_id' => 1,
                'ai_summary_status' => 'completed',
                'ai_summary_generated_at' => null,
                'summary' => [],
                'message' => null,
                'regenerated' => false,
            ]);
        });

        $department = Department::factory()->create();

        $this->task = Task::factory()->create([
            'department_id' => $department->id,
            'status' => 'in_progress',
        ]);

        $employee = Employee::factory()->create(['user_id' => null]);
        $this->user = User::factory()->create([
            'role_id' => RoleModel::query()->where('name', Role::Employee->value)->firstOrFail()->id,
        ]);
        $employee->update(['user_id' => $this->user->id]);
        $this->employee = $employee->fresh();

        $this->assignment = TaskAssignment::factory()->create([
            'task_id' => $this->task->id,
            'employee_id' => $this->employee->id,
            'status' => 'in_progress',
        ]);

        $this->withHeader('Origin', 'http://localhost:5173');
        $this->actingAs($this->user, 'sanctum');
    }

    /**
     * @return array<string, string|int>
     */
    private function validPayload(): array
    {
        return [
            'task_id' => $this->task->id,
            'title' => 'November 2026 Weekly Report',
            'report_type' => 'Weekly Report',
            'reporting_period' => 'Nov 1-7, 2026',
            'report_description' => 'Covered the planned teaching and examination tasks.',
            'accomplishments' => 'Prepared and reviewed the examination materials.',
            'completed_tasks' => 'Examination materials prepared.',
            'challenges_encountered' => 'No blockers encountered.',
            'next_plans' => 'Print and distribute the reviewed materials.',
        ];
    }

    public function test_a_valid_report_can_be_created_and_submitted_without_attachments(): void
    {
        $create = $this->postJson('/api/v1/employee/reports', $this->validPayload());

        $create->assertCreated()
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.report.status', 'draft');

        $reportId = (int) $create->json('data.report.id');
        $this->assertDatabaseHas('reports', ['id' => $reportId, 'status' => 'draft']);

        // No files were uploaded, so none may be required or invented.
        $create->assertJsonPath('data.report.files', []);
        $this->assertDatabaseCount('report_files', 0);

        $submit = $this->postJson("/api/v1/employee/reports/{$reportId}/submit");

        $submit->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.report.status', 'submitted');

        $report = Report::findOrFail($reportId);
        $this->assertSame('submitted', $report->status?->value ?? (string) $report->status);
        $this->assertNotNull($report->submitted_at);
    }

    public function test_the_assignment_id_is_rejected_with_a_task_specific_message(): void
    {
        // The report API expects task_assignments.task_id, not task_assignments.id.
        $payload = $this->validPayload();
        $payload['task_id'] = $this->assignment->id !== $this->task->id
            ? $this->assignment->id
            : $this->task->id + 1000;

        $this->postJson('/api/v1/employee/reports', $payload)
            ->assertStatus(422)
            ->assertJsonValidationErrors('task_id')
            ->assertJsonPath('errors.task_id.0', 'You are not assigned to this task.');
    }

    public function test_submit_reports_each_missing_required_field_by_name(): void
    {
        // Drafts only need a task and a title.
        $create = $this->postJson('/api/v1/employee/reports', [
            'task_id' => $this->task->id,
            'title' => 'Incomplete draft',
        ])->assertCreated();

        $reportId = (int) $create->json('data.report.id');

        $this->postJson("/api/v1/employee/reports/{$reportId}/submit")
            ->assertStatus(422)
            ->assertJsonValidationErrors([
                'report_type',
                'reporting_period',
                'report_description',
                'accomplishments',
                'completed_tasks',
                'challenges_encountered',
                'next_plans',
            ])
            ->assertJsonPath('errors.report_type.0', 'Report type is required.')
            ->assertJsonPath('errors.next_plans.0', 'Next plans are required.');
    }
}
