<?php

namespace Tests\Feature\Api\V1\Reports;

use App\Enums\ReportStatus;
use App\Models\Department;
use App\Models\Employee;
use App\Models\Report;
use App\Models\ReportFile;
use App\Models\ReportVersion;
use App\Models\Role;
use App\Models\User;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * The shared report-file endpoint must serve real attachments only to callers
 * who may view the selected report, without ever exposing a storage path.
 */
class ReportFileAccessTest extends TestCase
{
    use RefreshDatabase;

    private Department $department;

    private Department $otherDepartment;

    private User $admin;

    private User $hr;

    private User $head;

    private User $otherHead;

    private User $employeeUser;

    private User $otherEmployeeUser;

    private Employee $otherEmployee;

    private Employee $employee;

    private Report $report;

    private ReportFile $file;

    private string $pdf;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolePermissionSeeder::class);
        Storage::fake('public');

        $this->department = Department::factory()->create(['name' => 'College of Information Technology']);
        $this->otherDepartment = Department::factory()->create(['name' => 'College of Business']);

        $this->admin = $this->userWithRole('admin');
        $this->hr = $this->userWithRole('hr');
        [$this->head] = $this->userWithRoleAndDepartment('department_head', $this->department);
        [$this->otherHead] = $this->userWithRoleAndDepartment('department_head', $this->otherDepartment);
        [$this->employeeUser, $this->employee] = $this->userWithRoleAndDepartment('employee', $this->department);
        [$this->otherEmployeeUser, $this->otherEmployee] = $this->userWithRoleAndDepartment('employee', $this->otherDepartment);

        $this->report = Report::factory()->create([
            'employee_id' => $this->employee->id,
            'status' => ReportStatus::Submitted,
        ]);

        $this->pdf = "%PDF-1.4\n1 0 obj\n<< /Type /Catalog >>\nendobj\n%%EOF\n";
        $this->file = $this->createFileForReport($this->report, 'Annex A.pdf', $this->pdf);
    }

    private function userWithRole(string $roleName): User
    {
        return User::factory()->create([
            'role_id' => Role::query()->where('name', $roleName)->firstOrFail()->id,
        ]);
    }

    /**
     * @return array{0: User, 1: Employee}
     */
    private function userWithRoleAndDepartment(string $roleName, Department $department): array
    {
        $user = $this->userWithRole($roleName);
        $employee = Employee::factory()->create([
            'user_id' => $user->id,
            'department_id' => $department->id,
        ]);

        return [$user, $employee];
    }

    private function createFileForReport(Report $report, string $name, string $contents): ReportFile
    {
        $version = ReportVersion::factory()->create(['report_id' => $report->id]);
        $path = 'reports/'.$report->id.'/'.uniqid('', true).'.pdf';

        Storage::disk('public')->put($path, $contents);

        return ReportFile::factory()->create([
            'report_id' => $report->id,
            'report_version_id' => $version->id,
            'original_filename' => $name,
            'stored_filename' => basename($path),
            'storage_disk' => 'public',
            'file_path' => $path,
            'mime_type' => 'application/pdf',
            'file_size' => strlen($contents),
        ]);
    }

    private function login(User $user): void
    {
        $this->withHeader('Origin', 'http://localhost:5173');
        $this->actingAs($user, 'sanctum');
    }

    private function fileUrl(Report $report, ReportFile $file): string
    {
        return '/api/v1/reports/'.$report->id.'/files/'.$file->id;
    }

    public function test_admin_opens_and_downloads_an_authorized_attachment(): void
    {
        $this->login($this->admin);

        $this->get($this->fileUrl($this->report, $this->file))
            ->assertOk()
            ->assertHeader('Content-Type', 'application/pdf')
            ->assertHeader('Content-Disposition', 'inline; filename="Annex A.pdf"');

        $this->get($this->fileUrl($this->report, $this->file).'?download=1')
            ->assertOk()
            ->assertHeader('Content-Disposition', 'attachment; filename="Annex A.pdf"');
    }

    public function test_hr_can_view_an_authorized_attachment(): void
    {
        $this->login($this->hr);

        $response = $this->get($this->fileUrl($this->report, $this->file))
            ->assertOk()
            ->assertHeader('Content-Type', 'application/pdf');

        $this->assertSame($this->pdf, $response->streamedContent());
    }

    public function test_employee_can_view_their_own_attachment(): void
    {
        $this->login($this->employeeUser);

        $response = $this->get($this->fileUrl($this->report, $this->file))->assertOk();

        $this->assertSame($this->pdf, $response->streamedContent());
    }

    public function test_department_head_can_view_an_attachment_in_their_department(): void
    {
        $this->login($this->head);

        $this->get($this->fileUrl($this->report, $this->file))
            ->assertOk()
            ->assertHeader('Content-Type', 'application/pdf');
    }

    public function test_department_head_cannot_view_a_report_from_another_department(): void
    {
        $otherReport = Report::factory()->create([
            'employee_id' => $this->otherEmployee->id,
            'status' => ReportStatus::Submitted,
        ]);
        $otherFile = $this->createFileForReport($otherReport, 'Business.pdf', $this->pdf);

        $this->login($this->head);

        $this->get($this->fileUrl($otherReport, $otherFile))
            ->assertForbidden()
            ->assertJsonPath('message', 'Report does not belong to your department.');
    }

    public function test_employee_cannot_view_another_employees_attachment(): void
    {
        $this->login($this->otherEmployeeUser);

        $this->get($this->fileUrl($this->report, $this->file))
            ->assertForbidden()
            ->assertJsonPath('message', 'You are not authorized to view this attachment.');
    }

    public function test_a_file_from_another_report_is_rejected(): void
    {
        $otherReport = Report::factory()->create([
            'employee_id' => $this->employee->id,
            'status' => ReportStatus::Submitted,
        ]);
        $otherFile = $this->createFileForReport($otherReport, 'Different Report.pdf', $this->pdf);

        $this->login($this->admin);

        $this->get($this->fileUrl($this->report, $otherFile))
            ->assertNotFound()
            ->assertJsonPath('message', 'Attachment not found for this report.');
    }

    public function test_a_missing_physical_file_returns_a_clear_404(): void
    {
        Storage::disk('public')->delete($this->file->file_path);
        $this->login($this->admin);

        $this->get($this->fileUrl($this->report, $this->file))
            ->assertNotFound()
            ->assertJsonPath('message', 'Attachment file not found.');
    }

    public function test_unauthenticated_request_returns_a_json_401(): void
    {
        $this->withHeader('Origin', 'http://localhost:5173');

        $this->getJson($this->fileUrl($this->report, $this->file))
            ->assertUnauthorized()
            ->assertJsonPath('success', false)
            ->assertJsonPath('message', 'Unauthenticated');
    }

    public function test_admin_report_detail_exposes_api_urls_instead_of_private_storage_paths(): void
    {
        $this->login($this->admin);

        $this->getJson('/api/v1/admin/reports/'.$this->report->id)
            ->assertOk()
            ->assertJsonPath('data.files.0.id', $this->file->id)
            ->assertJsonPath('data.files.0.url', $this->fileUrl($this->report, $this->file))
            ->assertJsonPath('data.files.0.download_url', $this->fileUrl($this->report, $this->file).'?download=1');
    }

    public function test_serving_the_attachment_does_not_change_report_records(): void
    {
        $beforeReport = $this->report->fresh()->toArray();
        $beforeFile = $this->file->fresh()->toArray();

        $this->login($this->admin);
        $this->get($this->fileUrl($this->report, $this->file))->assertOk();

        $this->assertSame($beforeReport, $this->report->fresh()->toArray());
        $this->assertSame($beforeFile, $this->file->fresh()->toArray());
    }
}
