<?php

namespace Tests\Feature\Api\Admin;

use App\Models\AiAnalysis;
use App\Models\AiInsight;
use App\Models\Department;
use App\Models\Employee;
use App\Models\Report;
use App\Models\User;
use App\Services\AiReports\Ai\Contracts\AiCompletion;
use App\Services\AiReports\Ai\Contracts\AiProvider;
use App\Services\AiReports\Ai\Contracts\AiRequest;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\CreatesUsers;
use Tests\TestCase;

/**
 * Executive Report AI insight contract.
 *
 * The Executive Report must show ONLY genuine persisted AI output and must
 * never surface provider/model names, endpoints, API errors or other technical
 * details. Those belong to the AI & NLP Monitoring page.
 */
class AdminExecutiveInsightTest extends TestCase
{
    use CreatesUsers;
    use RefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed([RolePermissionSeeder::class]);
        $this->admin = $this->adminUser();
    }

    private function bindProvider(string $text = "Executive summary based on live metrics.\n\nKey observations\n- Completion is steady.\n\nActionable recommendations\n- Review overdue deliverables."): void
    {
        config([
            'ai_reports.ai.provider' => 'groq',
            'ai_reports.ai.model' => 'openai/gpt-oss-120b',
            'ai_reports.ai.http.endpoint' => 'https://api.groq.com/openai/v1/chat/completions',
            'ai_reports.ai.http.api_key' => 'test-key-not-real',
        ]);

        $this->app->instance(AiProvider::class, new class($text) implements AiProvider
        {
            public function __construct(private string $text) {}

            public function name(): string
            {
                return 'groq';
            }

            public function complete(string $system, string $user, AiRequest $request): AiCompletion
            {
                return new AiCompletion($this->text, $this->name(), $request->model, ['mock' => true]);
            }
        });
    }

    public function test_executive_report_hides_ai_section_and_provider_details_when_no_insight_exists(): void
    {
        $department = Department::factory()->create();
        Employee::factory()->create(['department_id' => $department->id]);

        $this->actingAs($this->admin, 'sanctum')
            ->getJson('/api/v1/admin/executive-dashboard')
            ->assertOk()
            ->assertJsonPath('data.ai_executive_summary.available', false)
            ->assertJsonPath('data.ai_executive_summary.content', null)
            ->assertJsonPath('data.ai_executive_summary.source', null)
            ->assertJsonMissingPath('data.ai_executive_summary.provider_status')
            ->assertJsonMissingPath('data.ai_executive_summary.items');
    }

    public function test_generated_executive_insight_is_persisted_and_returned_by_the_report(): void
    {
        $department = Department::factory()->create();
        Employee::factory()->create(['department_id' => $department->id]);
        $this->bindProvider();

        $this->actingAs($this->admin, 'sanctum')
            ->postJson('/api/v1/admin/ai-insights/generate-executive')
            ->assertCreated()
            ->assertJsonPath('data.insight.type', 'EXECUTIVE_INSIGHT')
            ->assertJsonPath('data.human_verification_required', true)
            ->assertJsonPath('data.advisory_only', true);

        $insight = AiInsight::query()->firstOrFail();
        $this->assertSame('EXECUTIVE_INSIGHT', $insight->type?->value);
        $this->assertNull($insight->employee_id);
        $this->assertNull($insight->department_id);
        $this->assertSame('groq', data_get($insight->metadata, 'provenance.provider'));
        $this->assertSame('institution', data_get($insight->metadata, 'provenance.scope'));

        $this->actingAs($this->admin, 'sanctum')
            ->getJson('/api/v1/admin/executive-dashboard')
            ->assertOk()
            ->assertJsonPath('data.ai_executive_summary.available', true)
            ->assertJsonPath('data.ai_executive_summary.source', 'ai_generated')
            ->assertJsonPath('data.ai_executive_summary.content', $insight->content)
            ->assertJsonPath('data.ai_executive_summary.human_verification_required', true)
            ->assertJsonMissingPath('data.ai_executive_summary.provider_status');
    }

    public function test_generation_failure_is_reported_without_provider_or_api_details(): void
    {
        $department = Department::factory()->create();
        Employee::factory()->create(['department_id' => $department->id]);

        config([
            'ai_reports.ai.provider' => 'groq',
            'ai_reports.ai.model' => 'openai/gpt-oss-120b',
            'ai_reports.ai.http.endpoint' => 'https://api.groq.com/openai/v1/chat/completions',
            'ai_reports.ai.http.api_key' => 'test-key-not-real',
        ]);

        $this->app->instance(AiProvider::class, new class implements AiProvider
        {
            public function name(): string
            {
                return 'groq';
            }

            public function complete(string $system, string $user, AiRequest $request): AiCompletion
            {
                throw new \RuntimeException('HTTP 401: Invalid API Key gsk_secret_value');
            }
        });

        $response = $this->actingAs($this->admin, 'sanctum')
            ->postJson('/api/v1/admin/ai-insights/generate-executive')
            ->assertStatus(503)
            ->assertJsonPath('success', false)
            ->assertJsonPath('message', 'AI insight generation is currently unavailable.');

        $body = strtolower((string) $response->getContent());
        $this->assertStringNotContainsString('groq', $body);
        $this->assertStringNotContainsString('gsk_secret', $body);
        $this->assertStringNotContainsString('http 401', $body);

        $this->assertSame(0, AiInsight::query()->count());
    }

    public function test_executive_insight_generation_is_admin_only(): void
    {
        $division = Department::factory()->create();
        $employeeUser = $this->employeeUser($division);

        $this->actingAs($employeeUser->user, 'sanctum')
            ->postJson('/api/v1/admin/ai-insights/generate-executive')
            ->assertForbidden();
    }

    public function test_ai_monitoring_exposes_provider_status_request_history_and_error_logs(): void
    {
        $department = Department::factory()->create();
        $employee = Employee::factory()->create(['department_id' => $department->id]);
        $report = Report::factory()->create(['employee_id' => $employee->id]);

        config([
            'ai_reports.ai.provider' => 'groq',
            'ai_reports.ai.model' => 'openai/gpt-oss-120b',
            'ai_reports.ai.http.endpoint' => 'https://api.groq.com/openai/v1/chat/completions',
            'ai_reports.ai.http.api_key' => 'test-key-not-real',
        ]);

        AiInsight::factory()->create([
            'type' => 'EXECUTIVE_INSIGHT',
            'metadata' => [
                'provenance' => [
                    'provider' => 'groq',
                    'model' => 'openai/gpt-oss-120b',
                    'scope' => 'institution',
                ],
            ],
        ]);

        AiAnalysis::factory()->create([
            'report_id' => $report->id,
            'provider' => 'groq',
            'model' => 'openai/gpt-oss-120b',
            'status' => 'failed',
            'error_message' => 'AI provider rate limit for openai/gpt-oss-120b',
        ]);

        $this->actingAs($this->admin, 'sanctum')
            ->getJson('/api/v1/admin/ai/status')
            ->assertOk()
            ->assertJsonPath('data.provider_status.configured_provider', fn ($value) => is_string($value))
            ->assertJsonPath('data.provider_status.connected', true)
            ->assertJsonPath('data.error_logs.0.error_message', 'AI provider rate limit for openai/gpt-oss-120b')
            ->assertJsonPath('data.request_history.0.status', 'failed')
            ->assertJsonStructure([
                'data' => [
                    'provider_status' => ['configured', 'connected', 'last_successful_ai_request', 'data_source_label'],
                    'request_history',
                    'insight_history',
                    'error_logs',
                    'counts' => ['total_runs', 'live_runs', 'sample_runs', 'failed_runs'],
                    'latest_executive_insight',
                ],
            ]);
    }
}
