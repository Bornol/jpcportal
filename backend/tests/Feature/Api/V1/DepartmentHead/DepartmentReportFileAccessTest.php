<?php

namespace Tests\Feature\Api\V1\DepartmentHead;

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
 * Department Heads may view/download only attachments of submitted reports
 * owned by employees in their own department. The PDFs are streamed from the
 * configured Storage disk through an authenticated API route; raw storage
 * paths are never exposed to the browser.
 */
class DepartmentReportFileAccessTest extends TestCase
{
    use RefreshDatabase;

    private Department $department;

    private Department $otherDepartment;

    private User $head;

    private User $otherHead;

    private User $employeeUser;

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

        [$this->head] = $this->userWithEmployee('department_head', $this->department);
        [$this->otherHead] = $this->userWithEmployee('department_head', $this->otherDepartment);
        [$this->employeeUser, $this->employee] = $this->userWithEmployee('employee', $this->department);

        $this->report = Report::factory()->create([
            'employee_id' => $this->employee->id,
            'status' => ReportStatus::Submitted,
        ]);

        $this->pdf = "%PDF-1.4\n1 0 obj\n<< /Type /Catalog >>\nendobj\n%%EOF\n";
        $this->file = $this->createFileForReport($this->report, 'Own Department Report.pdf', $this->pdf);
    }

    /**
     * @return array{0: User, 1: Employee}
     */
    private function userWithEmployee(string $roleName, Department $department): array
    {
        $roleId = Role::query()->where('name', $roleName)->firstOrFail()->id;
        $user = User::factory()->create(['role_id' => $roleId]);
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
        return '/api/v1/department-head/reports/'.$report->id.'/files/'.$file->id;
    }

    public function test_report_detail_returns_authorized_api_urls_instead_of_storage_paths(): void
    {
        $this->login($this->head);

        $url = $this->fileUrl($this->report, $this->file);

        $this->getJson('/api/v1/department-head/reports/'.$this->report->id)
            ->assertOk()
            ->assertJsonPath('data.id', $this->report->id)
            ->assertJsonPath('data.files.0.id', $this->file->id)
            ->assertJsonPath('data.files.0.name', 'Own Department Report.pdf')
            ->assertJsonPath('data.files.0.url', $url)
            ->assertJsonPath('data.files.0.download_url', $url.'?download=1');
    }

    public function test_department_head_can_view_the_existing_pdf_inline(): void
    {
        $this->login($this->head);

        $response = $this->get($this->fileUrl($this->report, $this->file))
            ->assertOk()
            ->assertHeader('Content-Type', 'application/pdf')
            ->assertHeader('Content-Disposition', 'inline; filename="Own Department Report.pdf"');

        $this->assertSame($this->pdf, $response->streamedContent());
        $this->assertDatabaseHas('report_files', [
            'id' => $this->file->id,
            'report_id' => $this->report->id,
            'file_path' => $this->file->file_path,
        ]);
    }

    public function test_department_head_can_download_the_existing_pdf(): void
    {
        $this->login($this->head);

        $response = $this->get($this->fileUrl($this->report, $this->file).'?download=1')
            ->assertOk()
            ->assertHeader('Content-Type', 'application/pdf')
            ->assertHeader('Content-Disposition', 'attachment; filename="Own Department Report.pdf"');

        $this->assertSame($this->pdf, $response->streamedContent());
    }

    public function test_a_file_from_another_report_is_not_served_for_the_selected_report(): void
    {
        $otherReport = Report::factory()->create([
            'employee_id' => $this->employee->id,
            'status' => ReportStatus::Submitted,
        ]);
        $otherContents = "%PDF-1.4\nother report\n%%EOF\n";
        $otherFile = $this->createFileForReport($otherReport, 'Other Report.pdf', $otherContents);

        $this->login($this->head);

        $this->get($this->fileUrl($this->report, $otherFile))
            ->assertNotFound()
            ->assertJsonPath('message', 'Attachment not found for this report.');
    }

    public function test_missing_physical_file_returns_a_clear_404(): void
    {
        Storage::disk('public')->delete($this->file->file_path);

        $this->login($this->head);

        $this->get($this->fileUrl($this->report, $this->file))
            ->assertNotFound()
            ->assertJsonPath('message', 'Attachment file not found.');
    }

    public function test_head_cannot_access_a_report_from_another_department(): void
    {
        $otherEmployee = Employee::factory()->create([
            'department_id' => $this->otherDepartment->id,
            'user_id' => null,
        ]);
        $otherReport = Report::factory()->create([
            'employee_id' => $otherEmployee->id,
            'status' => ReportStatus::Submitted,
        ]);
        $otherFile = $this->createFileForReport($otherReport, 'Business Report.pdf', $this->pdf);

        $this->login($this->head);

        $this->get($this->fileUrl($otherReport, $otherFile))
            ->assertForbidden()
            ->assertJsonPath('message', 'Report does not belong to your department.');
    }

    public function test_non_department_head_cannot_use_the_file_endpoint(): void
    {
        $this->login($this->employeeUser);

        $this->get($this->fileUrl($this->report, $this->file))->assertForbidden();
    }

    public function test_an_expired_session_receives_a_json_401(): void
    {
        $this->withHeader('Origin', 'http://localhost:5173');

        $this->getJson($this->fileUrl($this->report, $this->file))
            ->assertUnauthorized()
            ->assertJsonPath('success', false)
            ->assertJsonPath('message', 'Unauthenticated');
    }

    public function test_reading_the_pdf_does_not_change_the_report_or_attachment_records(): void
    {
        $beforeReport = $this->report->fresh()->toArray();
        $beforeFile = $this->file->fresh()->toArray();

        $this->login($this->head);
        $this->get($this->fileUrl($this->report, $this->file))->assertOk();
        $this->get($this->fileUrl($this->report, $this->file).'?download=1')->assertOk();

        $this->assertSame($beforeReport, $this->report->fresh()->toArray());
        $this->assertSame($beforeFile, $this->file->fresh()->toArray());
    }
}
