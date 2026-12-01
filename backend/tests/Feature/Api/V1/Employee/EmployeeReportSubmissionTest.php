<?php

namespace Tests\Feature\Api\V1\Employee;

use App\Enums\ReportStatus;
use App\Enums\Role;
use App\Models\Department;
use App\Models\Employee;
use App\Models\Report;
use App\Models\ReportFile;
use App\Models\ReportVersion;
use App\Models\Role as RoleModel;
use App\Models\Task;
use App\Models\TaskAssignment;
use App\Models\User;
use App\Services\Reports\EmployeeReportSummaryService;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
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
        Storage::fake('public');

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

    private function pdf(string $name, int $kilobytes = 64): UploadedFile
    {
        return UploadedFile::fake()->create($name, $kilobytes, 'application/pdf');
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

    public function test_employee_creates_report_with_pdf_attachment(): void
    {
        $payload = $this->validPayload();
        $payload['attachments'] = [$this->pdf('supporting-report.pdf')];

        $response = $this->postJson('/api/v1/employee/reports', $payload)
            ->assertCreated()
            ->assertJsonPath('data.report.status', 'draft');

        $reportId = (int) $response->json('data.report.id');

        $version = ReportVersion::where('report_id', $reportId)->sole();
        $file = ReportFile::where('report_id', $reportId)->sole();

        $this->assertSame(1, (int) $version->version_number);
        $this->assertSame((int) $version->id, (int) $file->report_version_id);
        $this->assertSame($reportId, (int) $file->report_id);
        $this->assertSame('supporting-report.pdf', $file->original_filename);
        $this->assertSame('public', $file->storage_disk);
        $this->assertSame('application/pdf', $file->mime_type);
        $this->assertGreaterThan(0, (int) $file->file_size);
        $this->assertSame(64, strlen((string) $file->checksum));
        $this->assertSame($this->user->id, (int) $file->uploaded_by);
        $this->assertNotNull($file->stored_filename);
        Storage::disk('public')->assertExists($file->file_path);
    }

    public function test_employee_saves_draft_with_attachment(): void
    {
        $create = $this->postJson('/api/v1/employee/reports', [
            'task_id' => $this->task->id,
            'title' => 'Draft before evidence',
        ])->assertCreated();

        $reportId = (int) $create->json('data.report.id');

        $this->putJson("/api/v1/employee/reports/{$reportId}", [
            'title' => 'Draft with evidence',
            'attachments' => [$this->pdf('draft-evidence.pdf', 48)],
        ])->assertOk()->assertJsonPath('data.report.status', 'draft');

        $version = ReportVersion::where('report_id', $reportId)->sole();
        $file = ReportFile::where('report_id', $reportId)->sole();

        $this->assertSame(1, (int) $version->version_number);
        $this->assertSame((int) $version->id, (int) $file->report_version_id);
        $this->assertSame($reportId, (int) $file->report_id);
        $this->assertSame('draft-evidence.pdf', $file->original_filename);
        Storage::disk('public')->assertExists($file->file_path);

        $this->assertDatabaseCount('report_versions', 1);
        $this->assertDatabaseCount('report_files', 1);
    }

    public function test_employee_submits_report_with_multiple_attachments(): void
    {
        $create = $this->postJson('/api/v1/employee/reports', [
            'task_id' => $this->task->id,
            'title' => 'Submission with evidence',
        ])->assertCreated();

        $reportId = (int) $create->json('data.report.id');

        $payload = $this->validPayload();
        $payload['attachments'] = [
            $this->pdf('evidence.pdf', 96),
            UploadedFile::fake()->create('notes.txt', 32, 'text/plain'),
        ];

        $this->postJson("/api/v1/employee/reports/{$reportId}/submit", $payload)
            ->assertOk()
            ->assertJsonPath('data.report.status', 'submitted');

        $version = ReportVersion::where('report_id', $reportId)->sole();
        $files = ReportFile::where('report_id', $reportId)->orderBy('id')->get();

        $this->assertCount(2, $files);
        foreach ($files as $file) {
            $this->assertSame((int) $version->id, (int) $file->report_version_id);
            $this->assertSame($reportId, (int) $file->report_id);
            $this->assertNotNull($file->original_filename);
            $this->assertNotNull($file->stored_filename);
            $this->assertSame('public', $file->storage_disk);
            $this->assertNotNull($file->file_path);
            $this->assertNotNull($file->mime_type);
            $this->assertGreaterThan(0, (int) $file->file_size);
            $this->assertSame(64, strlen((string) $file->checksum));
            $this->assertSame($this->user->id, (int) $file->uploaded_by);
            Storage::disk('public')->assertExists($file->file_path);
        }

        $this->assertDatabaseCount('report_versions', 1);
    }

    public function test_invalid_attachment_is_rejected_before_any_report_is_written(): void
    {
        $payload = $this->validPayload();
        $payload['attachments'] = [UploadedFile::fake()->create('malware.exe', 16)];

        $this->postJson('/api/v1/employee/reports', $payload)
            ->assertStatus(422)
            ->assertJsonValidationErrors('attachments.0');

        $this->assertDatabaseCount('reports', 0);
        $this->assertDatabaseCount('report_versions', 0);
        $this->assertDatabaseCount('report_files', 0);
    }

    public function test_failed_submission_rolls_back_attachments_and_deletes_stored_files(): void
    {
        $create = $this->postJson('/api/v1/employee/reports', [
            'task_id' => $this->task->id,
            'title' => 'Incomplete draft',
        ])->assertCreated();

        $reportId = (int) $create->json('data.report.id');

        $this->postJson("/api/v1/employee/reports/{$reportId}/submit", [
            'attachments' => [$this->pdf('incomplete-evidence.pdf')],
        ])->assertStatus(422)->assertJsonValidationErrors('report_description');

        $report = Report::findOrFail($reportId);
        $this->assertSame('draft', $report->status?->value ?? (string) $report->status);

        $this->assertDatabaseCount('report_versions', 0);
        $this->assertDatabaseCount('report_files', 0);
        $this->assertSame([], Storage::disk('public')->allFiles("reports/{$reportId}"));
    }

    public function test_employee_cannot_upload_attachment_to_another_employees_report(): void
    {
        $otherRole = RoleModel::query()->where('name', Role::Employee->value)->firstOrFail();
        $otherUser = User::factory()->create(['role_id' => $otherRole->id]);
        Employee::factory()->create(['user_id' => $otherUser->id]);

        $create = $this->postJson('/api/v1/employee/reports', $this->validPayload())->assertCreated();
        $reportId = (int) $create->json('data.report.id');

        $payload = $this->validPayload();
        $payload['attachments'] = [$this->pdf('not-mine.pdf')];

        $this->actingAs($otherUser, 'sanctum')
            ->postJson("/api/v1/employee/reports/{$reportId}/submit", $payload)
            ->assertNotFound();

        $this->assertDatabaseCount('report_files', 0);
        $this->assertDatabaseCount('report_versions', 0);
    }

    public function test_employee_can_revise_and_resubmit_with_attachments(): void
    {
        $payload = $this->validPayload();
        $payload['attachments'] = [$this->pdf('initial-evidence.pdf')];

        $create = $this->postJson('/api/v1/employee/reports', $payload)->assertCreated();
        $reportId = (int) $create->json('data.report.id');

        $this->postJson("/api/v1/employee/reports/{$reportId}/submit")
            ->assertOk()
            ->assertJsonPath('data.report.status', 'submitted');

        $report = Report::findOrFail($reportId);
        $report->forceFill(['status' => ReportStatus::RevisionRequired])->save();

        $this->postJson("/api/v1/employee/reports/{$reportId}/revision", [
            'revision_notes' => 'Please attach the corrected figures.',
        ])->assertOk();

        $this->assertSame(2, (int) Report::findOrFail($reportId)->version);
        // The current-version snapshot is reused rather than duplicated.
        $this->assertDatabaseCount('report_versions', 1);

        $resubmit = $this->validPayload();
        $resubmit['attachments'] = [$this->pdf('revised-evidence.pdf', 72)];

        $this->postJson("/api/v1/employee/reports/{$reportId}/submit", $resubmit)
            ->assertOk()
            ->assertJsonPath('data.report.status', 'submitted');

        $versions = ReportVersion::where('report_id', $reportId)->orderBy('version_number')->get();
        $files = ReportFile::where('report_id', $reportId)->orderBy('id')->get();

        $this->assertCount(2, $versions);
        $this->assertCount(2, $files);
        $this->assertSame((int) $versions[0]->id, (int) $files[0]->report_version_id);
        $this->assertSame((int) $versions[1]->id, (int) $files[1]->report_version_id);
        $this->assertSame('initial-evidence.pdf', $files[0]->original_filename);
        $this->assertSame('revised-evidence.pdf', $files[1]->original_filename);
    }
}
