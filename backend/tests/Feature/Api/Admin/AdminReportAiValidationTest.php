<?php

namespace Tests\Feature\Api\Admin;

use App\Models\AiAnalysis;
use App\Models\AiValidationResult;
use App\Models\Employee;
use App\Models\Report;
use App\Models\Task;
use App\Services\AiReports\ReportTextExtractor;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\Support\CreatesUsers;
use Tests\TestCase;

/**
 * Report Monitoring must use the configured provider on the submitted report
 * itself, persist the genuine result, and never present seeded sample scores
 * as live AI output.
 */
class AdminReportAiValidationTest extends TestCase
{
    use CreatesUsers;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed([RolePermissionSeeder::class]);
        $this->loginAs($this->adminUser());

        config([
            'ai_reports.ai.provider' => 'groq',
            'ai_reports.ai.model' => 'openai/gpt-oss-120b',
            'ai_reports.ai.http.endpoint' => 'https://api.groq.com/openai/v1/chat/completions',
            'ai_reports.ai.http.api_key' => 'test-key',
            'ai_reports.ai.analysis_version' => 'v1.0',
            'ai_reports.analysis.reuse_completed' => true,
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function completionPayload(): array
    {
        return [
            'task_alignment_score' => 0.88,
            'reference_alignment_score' => 0.74,
            'reference_anchor_score' => 0.70,
            'completeness_score' => 0.81,
            'relevance_score' => 0.86,
            'evidence_score' => 0.79,
            'clarity_score' => 0.90,
            'overall_score' => 0.82,
            'requirement_match' => 'partially_matched',
            'result' => 'warning',
            'confidence' => 0.91,
            'explanation' => 'The narrative describes data collection but does not attach the signed minutes.',
            'missing_requirements' => ['Signed department consultation minutes.'],
            'observations' => ['Enrollment and faculty-load data are described in the narrative.'],
            'recommendations' => ['Attach the signed consultation minutes before final review.'],
            'issues' => [[
                'category' => 'MISSING_SECTION',
                'severity' => 'medium',
                'finding' => 'No signed consultation minutes are evidenced.',
                'evidence' => 'The report references coordination but includes no attachment.',
                'recommendation' => 'Attach the signed minutes.',
            ]],
        ];
    }

    private function fakeProviderResponse(array $payload): void
    {
        Http::fake([
            'https://api.groq.com/openai/v1/chat/completions' => Http::response([
                'choices' => [[
                    'message' => ['content' => json_encode($payload, JSON_THROW_ON_ERROR)],
                ]],
            ], 200),
        ]);
    }

    /**
     * @return array{App\Models\Report, string}
     */
    private function reportWithCriteria(): array
    {
        $employee = Employee::factory()->create();
        $task = Task::factory()->create([
            'title' => 'Prepare Annual Departmental Report',
            'description' => 'Submit the annual accomplishment report.',
            'required_output' => 'Signed department consultation minutes and verified enrollment figures.',
        ]);

        $report = Report::factory()->approved()->create([
            'employee_id' => $employee->id,
            'task_id' => $task->id,
            'title' => 'Annual Departmental Accomplishment Report',
            'content' => 'The department collected verified enrollment figures and faculty load data for the annual report.',
            'accomplishments' => 'Drafted the first two sections and coordinated with faculty members.',
            'submitted_at' => now()->subDays(3),
        ]);

        return [$report->fresh(), 'Signed department consultation minutes and verified enrollment figures.'];
    }

    public function test_validation_uses_configured_provider_on_actual_content_and_persists_genuine_result(): void
    {
        [$report, $criteria] = $this->reportWithCriteria();
        $submittedAt = $report->submitted_at?->toIso8601String();
        $status = $report->status?->value;

        // A seeded row with the same input hash must not block the real run.
        $text = app(ReportTextExtractor::class)->extract($report)['text'];
        $sampleAnalysis = AiAnalysis::factory()->create([
            'report_id' => $report->id,
            'analysis_type' => 'validation',
            'provider' => 'jpc.sample',
            'model' => 'development-sample',
            'analysis_version' => 'v1.0',
            'status' => 'completed',
            'input_hash' => hash('sha256', $text),
        ]);
        AiValidationResult::factory()->create([
            'report_id' => $report->id,
            'ai_analysis_id' => $sampleAnalysis->id,
            'overall_score' => 0.99,
            'result' => 'pass',
        ]);

        $this->fakeProviderResponse($this->completionPayload());

        $response = $this->postJson("/api/v1/admin/report-monitoring/{$report->id}/validate");

        $response->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.executed', true)
            ->assertJsonPath('data.validation.is_available', true)
            ->assertJsonPath('data.validation.provenance', 'ai_generated')
            ->assertJsonPath('data.validation.provider', 'groq')
            ->assertJsonPath('data.validation.model', 'openai/gpt-oss-120b')
            ->assertJsonPath('data.validation.overall_score', 82)
            ->assertJsonPath('data.validation.result', 'warning')
            ->assertJsonPath('data.validation.missing_requirements.0', 'Signed department consultation minutes.')
            ->assertJsonPath('data.validation.observations.0', 'Enrollment and faculty-load data are described in the narrative.')
            ->assertJsonPath('data.validation.recommendations.0', 'Attach the signed consultation minutes before final review.')
            ->assertJsonPath('data.status', 'approved');

        Http::assertSent(function ($request) use ($criteria) {
            $body = $request->data();
            $prompt = data_get($body, 'messages.1.content', '');

            return data_get($body, 'model') === 'openai/gpt-oss-120b'
                && str_contains($prompt, $criteria)
                && str_contains($prompt, 'verified enrollment figures')
                && ! str_contains($prompt, 'jpc.sample');
        });

        $this->assertDatabaseHas('ai_analyses', [
            'report_id' => $report->id,
            'analysis_type' => 'validation',
            'provider' => 'groq',
            'model' => 'openai/gpt-oss-120b',
            'status' => 'completed',
        ]);

        $this->assertDatabaseHas('ai_validation_results', [
            'report_id' => $report->id,
            'ai_analysis_id' => AiAnalysis::query()->where('report_id', $report->id)->where('provider', 'groq')->value('id'),
            'overall_score' => 0.8200,
            'result' => 'warning',
        ]);

        $this->assertDatabaseHas('ai_validation_items', [
            'finding' => 'No signed consultation minutes are evidenced.',
        ]);

        $fresh = $report->fresh();
        $this->assertSame($status, $fresh->status?->value);
        $this->assertSame($submittedAt, $fresh->submitted_at?->toIso8601String());

        $history = $this->getJson("/api/v1/admin/report-monitoring/{$report->id}/validation-history");
        $history->assertOk()
            ->assertJsonPath('data.current.provenance', 'ai_generated')
            ->assertJsonPath('data.history.0.provenance', 'ai_generated')
            ->assertJsonPath('data.history.1.provenance', 'sample_excluded')
            ->assertJsonPath('data.history.1.overall_score', null);
    }

    public function test_provider_failure_reports_unavailable_without_persisting_a_score(): void
    {
        [$report] = $this->reportWithCriteria();

        Http::fake([
            'https://api.groq.com/openai/v1/chat/completions' => Http::response([
                'error' => ['message' => 'upstream unavailable'],
            ], 503),
        ]);

        $this->postJson("/api/v1/admin/report-monitoring/{$report->id}/validate")
            ->assertStatus(502)
            ->assertJsonPath('message', 'AI Validation Unavailable');

        $this->assertDatabaseMissing('ai_validation_results', ['report_id' => $report->id]);

        $monitoring = $this->getJson('/api/v1/admin/report-monitoring?per_page=50');
        $monitoring->assertOk();

        $row = collect($monitoring->json('data.items'))->firstWhere('id', $report->id);
        $this->assertNotNull($row);
        $this->assertNull($row['ai_validation_score']);
        $this->assertSame('AI Validation Unavailable', $row['ai_validation_message']);
        $this->assertFalse($row['ai_validation_available']);
    }
}
