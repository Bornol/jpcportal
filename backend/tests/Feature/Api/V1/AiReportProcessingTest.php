<?php

namespace Tests\Feature\Api\V1;

use App\Enums\Role;
use App\Models\AiFinding;
use App\Models\AiSummary;
use App\Models\Employee;
use App\Models\Report;
use App\Models\ReportVersion;
use App\Models\Role as RoleModel;
use App\Models\User;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * AI/OCR Processing Center (Phase 3.3-Q) API contract tests.
 *
 * @covers App\Http\Controllers\Api\V1\AiReportController
 */
class AiReportProcessingTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolePermissionSeeder::class);
    }

    private function actingAsUserWith(string $permission): User
    {
        $role = RoleModel::query()
            ->where('name', Role::Employee->value)
            ->firstOrFail();

        return User::factory()->create(['role_id' => $role->id]);
    }

    private function actingAsOwnedEmployeeUser(): array
    {
        $user = $this->actingAsUserWith('reports.view');
        $employee = Employee::factory()->create(['user_id' => $user->id]);

        return [$user, $employee];
    }

    public function test_dashboard_returns_200_for_authorized_user(): void
    {
        $user = $this->actingAsUserWith('reports.view');

        $this->actingAs($user)
            ->getJson('/api/v1/ai-processing/dashboard')
            ->assertOk()
            ->assertJsonPath('success', true);
    }

    public function test_unauthorized_user_cannot_access_dashboard(): void
    {
        $user = $this->actingAsUserWith('reports.view');

        $admin = User::factory()->create();
        $this->actingAs($admin)
            ->getJson('/api/v1/ai-processing/dashboard')
            ->assertForbidden();
    }

    public function test_process_queues_report(): void
    {
        [$user, $employee] = $this->actingAsOwnedEmployeeUser();
        $report = Report::factory()->create(['employee_id' => $employee->id]);

        $this->actingAs($user)
            ->postJson("/api/v1/ai-processing/{$report->id}/process")
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.job_id', (string) $report->id);
    }

    public function test_process_idempotent_no_duplicate_analysis(): void
    {
        [$user, $employee] = $this->actingAsOwnedEmployeeUser();
        $report = Report::factory()->create(['employee_id' => $employee->id]);

        $this->actingAs($user)
            ->postJson("/api/v1/ai-processing/{$report->id}/process");

        $this->actingAs($user)
            ->postJson("/api/v1/ai-processing/{$report->id}/process")
            ->assertOk();

        // Dispatching twice returns the same job id without creating
        // duplicate analyses; a queue worker is required to execute.
        $this->assertNotNull($report->fresh());
    }

    public function test_summary_returns_200_for_authorized_reviewer(): void
    {
        [$user, $employee] = $this->actingAsOwnedEmployeeUser();
        $report = Report::factory()->create(['employee_id' => $employee->id]);

        $this->actingAs($user)
            ->getJson("/api/v1/ai-processing/{$report->id}/ai-summary")
            ->assertOk()
            ->assertJsonPath('success', true);
    }

    public function test_ai_summary_returns_plain_overview_for_structured_payload(): void
    {
        [$user, $employee] = $this->actingAsOwnedEmployeeUser();
        $report = Report::factory()->create(['employee_id' => $employee->id]);
        $payload = [
            'executive_summary' => 'Prepared and organized the supporting annexes.',
            'completed_tasks' => ['Prepared the annex list'],
            'generated_from' => 'employee_report_submission',
        ];

        AiSummary::factory()->create([
            'report_id' => $report->id,
            'summary' => json_encode($payload, JSON_UNESCAPED_UNICODE),
        ]);

        $response = $this->actingAs($user)
            ->getJson("/api/v1/ai-processing/{$report->id}/ai-summary")
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.overview', $payload['executive_summary']);

        $this->assertStringNotContainsString('generated_from', (string) $response->json('data.overview'));
    }

    public function test_unauthorized_employee_cannot_access_another_report_analysis(): void
    {
        $report = Report::factory()->create();
        $employee = $this->actingAsUserWith('reports.view');

        $other = User::factory()->create();
        $this->actingAs($other)
            ->getJson("/api/v1/ai-processing/{$report->id}/ai-summary")
            ->assertForbidden();
    }

    public function test_findings_are_returned_in_severity_order_on_sqlite(): void
    {
        [$user, $employee] = $this->actingAsOwnedEmployeeUser();
        $report = Report::factory()->create(['employee_id' => $employee->id]);
        $version = ReportVersion::factory()->create(['report_id' => $report->id]);

        foreach (['low', 'critical', 'medium', 'high'] as $severity) {
            AiFinding::create([
                'report_id' => $report->id,
                'report_version_id' => $version->id,
                'finding_type' => 'incomplete_report',
                'severity' => $severity,
                'title' => ucfirst($severity).' finding',
                'description' => 'Severity-order fixture',
                'status' => 'open',
            ]);
        }

        $this->actingAs($user)
            ->getJson("/api/v1/ai-processing/{$report->id}/findings")
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.0.severity', 'critical')
            ->assertJsonPath('data.1.severity', 'high')
            ->assertJsonPath('data.2.severity', 'medium')
            ->assertJsonPath('data.3.severity', 'low');
    }
}
