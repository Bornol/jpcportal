<?php

namespace Tests\Feature\Api\V1\Employee;

use App\Enums\Role;
use App\Models\AiSummary;
use App\Models\Department;
use App\Models\Employee;
use App\Models\Report;
use App\Models\Role as RoleModel;
use App\Models\Task;
use App\Models\User;
use App\Services\AiReports\Ai\Contracts\AiCompletion;
use App\Services\AiReports\Ai\Contracts\AiProvider;
use App\Services\AiReports\Ai\Contracts\AiRequest;
use App\Services\AiReports\Ai\Exceptions\AiProviderException;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

/**
 * Employee report AI summary endpoint: real report content, configured
 * provider binding, persistence, regeneration without duplicate rows and
 * honest failure reporting.
 */
class EmployeeReportSummaryGenerationTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    private Employee $employee;

    private Task $task;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolePermissionSeeder::class);
        Queue::fake();

        $department = Department::factory()->create();
        $this->task = Task::factory()->create([
            'department_id' => $department->id,
            'status' => 'in_progress',
        ]);

        $this->employee = Employee::factory()->create(['user_id' => null]);
        $this->user = User::factory()->create([
            'role_id' => RoleModel::query()->where('name', Role::Employee->value)->firstOrFail()->id,
        ]);
        $this->employee->update(['user_id' => $this->user->id]);

        $this->actingAs($this->user, 'sanctum');
    }

    private function report(string $status = 'submitted'): Report
    {
        return Report::create([
            'task_id' => $this->task->id,
            'employee_id' => $this->employee->id,
            'title' => 'November 2026 Investigation Report',
            'report_type' => 'Weekly Report',
            'reporting_period' => 'Nov 1-7, 2026',
            'content' => 'Completed the preliminary investigation and prepared documentation.',
            'accomplishments' => 'Organized case files and prepared the initial report.',
            'completed_tasks_summary' => 'Case documentation prepared.',
            'challenges_encountered' => 'Some records were pending verification.',
            'next_plans' => 'Finalize the report and submit it for review.',
            'status' => $status,
            'version' => 1,
            'ai_summary_status' => 'not_generated',
        ]);
    }

    private function useProvider(string $json, string $provider = 'test-provider'): void
    {
        $this->app->instance(AiProvider::class, new class($json, $provider) implements AiProvider
        {
            public function __construct(private readonly string $json, private readonly string $provider) {}

            public function name(): string
            {
                return $this->provider;
            }

            public function complete(string $system, string $user, AiRequest $request): AiCompletion
            {
                return new AiCompletion($this->json, $this->provider, 'test-model');
            }
        });
    }

    private function useFailingProvider(string $message): void
    {
        $this->app->instance(AiProvider::class, new class($message) implements AiProvider
        {
            public function __construct(private readonly string $message) {}

            public function name(): string
            {
                return 'failing-provider';
            }

            public function complete(string $system, string $user, AiRequest $request): AiCompletion
            {
                throw new AiProviderException($this->message);
            }
        });
    }

    public function test_generate_persists_a_real_summary_from_report_content(): void
    {
        $this->useProvider(json_encode([
            'executive_summary' => 'Preliminary investigation completed and documentation prepared.',
            'accomplishments' => ['Organized case files'],
            'completed_tasks' => ['Prepared initial report'],
            'challenges' => ['Pending record verification'],
            'recommendations' => ['Verify outstanding records'],
            'next_steps' => ['Finalize and submit the report'],
        ], JSON_THROW_ON_ERROR));

        $report = $this->report();

        $this->postJson("/api/v1/employee/reports/{$report->id}/ai-summary")
            ->assertOk()
            ->assertJsonPath('data.ai_summary_status', 'generated')
            ->assertJsonPath('data.summary.executive_summary', 'Preliminary investigation completed and documentation prepared.');

        $fresh = $report->fresh();
        $this->assertSame('generated', $fresh->ai_summary_status);
        $this->assertNotNull($fresh->ai_summary);
        $this->assertSame('submitted', $fresh->status?->value ?? (string) $fresh->status);
        $this->assertSame(1, AiSummary::where('report_id', $report->id)->count());
    }

    public function test_regenerate_updates_the_existing_summary_without_duplicates(): void
    {
        $calls = new \stdClass;
        $calls->count = 0;

        $this->app->instance(AiProvider::class, new class($calls) implements AiProvider
        {
            public function __construct(private readonly \stdClass $calls) {}

            public function name(): string
            {
                return 'counting-provider';
            }

            public function complete(string $system, string $user, AiRequest $request): AiCompletion
            {
                $this->calls->count++;

                return new AiCompletion(json_encode([
                    'executive_summary' => 'Summary call '.$this->calls->count.'.',
                    'accomplishments' => ['Accomplishment '.$this->calls->count],
                ], JSON_THROW_ON_ERROR), 'counting-provider', 'test-model');
            }
        });

        $report = $this->report('approved');

        $this->postJson("/api/v1/employee/reports/{$report->id}/ai-summary")
            ->assertOk()
            ->assertJsonPath('data.summary.executive_summary', 'Summary call 1.');

        $summaryId = AiSummary::where('report_id', $report->id)->value('id');

        $this->postJson("/api/v1/employee/reports/{$report->id}/ai-summary", ['regenerate' => true])
            ->assertOk()
            ->assertJsonPath('data.regenerated', true)
            ->assertJsonPath('data.summary.executive_summary', 'Summary call 2.');

        $this->assertSame(2, $calls->count);
        $this->assertSame(1, AiSummary::where('report_id', $report->id)->count());
        $this->assertSame($summaryId, AiSummary::where('report_id', $report->id)->value('id'));
        $this->assertSame('approved', $report->fresh()->status?->value ?? (string) $report->fresh()->status);
    }

    public function test_provider_failure_returns_a_meaningful_message_and_preserves_the_report(): void
    {
        $this->useFailingProvider('cURL error 28: Operation timed out after 60000 milliseconds');

        $report = $this->report('approved');

        $response = $this->postJson("/api/v1/employee/reports/{$report->id}/ai-summary");

        $response->assertOk()
            ->assertJsonPath('data.ai_summary_status', 'unavailable')
            ->assertJsonPath('data.summary.executive_summary', null);

        $this->assertStringContainsString('temporarily unavailable', (string) $response->json('data.message'));
        $this->assertStringContainsString('timed out', (string) $response->json('data.details'));

        $fresh = $report->fresh();
        $this->assertSame('approved', $fresh->status?->value ?? (string) $fresh->status);
        $this->assertSame('unavailable', $fresh->ai_summary_status);
    }

    public function test_draft_report_cannot_generate_a_summary_until_submitted(): void
    {
        $this->useProvider('{}');
        $report = $this->report('draft');

        $this->postJson("/api/v1/employee/reports/{$report->id}/ai-summary")
            ->assertUnprocessable()
            ->assertJsonValidationErrors('report');
    }
}
