<?php

namespace Tests\Feature\Services;

use App\Models\Employee;
use App\Models\Permission;
use App\Models\Role;
use App\Models\Task;
use App\Models\TaskAssignment;
use App\Models\TaskProgress;
use App\Models\TaskProgressAssessment;
use App\Models\TaskSubmission;
use App\Models\User;
use App\Services\Employee\EmployeePortalService;
use App\Services\TaskManagement\TaskAssignmentService;
use App\Services\TaskManagement\TaskRequirementProgressService;
use App\Services\TaskManagement\TaskReviewService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Tests\Feature\Planning\PlanningTestCase;

/**
 * Evidence-based, requirement-driven task progress (Phase: automatic AI
 * progress tracking). These tests cover the acceptance scenarios end to end:
 * real submissions, the deterministic fake AI provider, weighted calculation,
 * revision/resubmission, reviewer visibility, manipulation rejection and the
 * preservation of existing history.
 */
class TaskRequirementProgressTest extends PlanningTestCase
{
    use RefreshDatabase;

    private function service(): TaskRequirementProgressService
    {
        return app(TaskRequirementProgressService::class);
    }

    private function submit(TaskAssignment $assignment, string $text, int $version = 1): TaskSubmission
    {
        return TaskSubmission::query()->create([
            'task_id' => $assignment->task_id,
            'task_assignment_id' => $assignment->id,
            'submitted_by' => $this->context()['user']->id,
            'method' => 'written',
            'written_response' => $text,
            'version' => $version,
            'submitted_at' => now(),
        ]);
    }

    private function assess(TaskAssignment $assignment, TaskSubmission $submission, string $trigger = 'task_submission'): TaskProgressAssessment
    {
        return $this->service()->assess(
            $assignment,
            $trigger,
            $submission,
            null,
            $this->context()['user'],
        );
    }

    private function userWithRole(string $roleName, array $permissions = []): User
    {
        $role = Role::query()->firstOrCreate(
            ['name' => $roleName],
            ['label' => ucfirst(str_replace('_', ' ', $roleName))],
        );

        foreach ($permissions as $permission) {
            $record = Permission::query()->firstOrCreate(
                ['name' => $permission],
                ['label' => $permission, 'group' => 'tasks'],
            );
            $role->permissions()->syncWithoutDetaching([$record->id]);
        }

        return User::factory()->create(['role_id' => $role->id]);
    }

    public function test_scenario_1_single_requirement_with_evidence_is_completed(): void
    {
        $task = $this->makeTask([
            'required_output' => 'Submit the monthly faculty report',
        ]);
        $assignment = $this->makeAssignment($task, ['progress_percentage' => 0]);

        $submission = $this->submit(
            $assignment,
            'I submitted the monthly faculty report with complete enrollment tables and verified totals.',
        );

        $assessment = $this->assess($assignment, $submission);

        $this->assertSame('completed', $assessment->status);
        $this->assertSame(100.0, (float) $assessment->calculated_progress);
        $this->assertSame(100.0, (float) $assignment->fresh()->progress_percentage);
        $this->assertCount(1, $assessment->results);
        $this->assertSame('completed', $assessment->results->first()->status);
        $this->assertNotEmpty($assessment->results->first()->evidence_reference);
    }

    public function test_scenario_2_multiple_weighted_requirements_are_credited(): void
    {
        $task = $this->makeTask([
            'required_output' => "Prepare the faculty roster\nSubmit the accreditation evidence",
        ]);
        $assignment = $this->makeAssignment($task, ['progress_percentage' => 0]);

        $submission = $this->submit(
            $assignment,
            'Prepared the faculty roster. Submitted accreditation evidence and supporting documents.',
        );

        $assessment = $this->assess($assignment, $submission);

        $this->assertSame(2, $assessment->results->count());
        $this->assertSame(50.0, (float) $assessment->results[0]->weight);
        $this->assertSame(50.0, (float) $assessment->results[1]->weight);
        $this->assertSame(100.0, (float) $assessment->calculated_progress);
        $this->assertSame(100.0, (float) $assignment->fresh()->progress_percentage);
    }

    public function test_scenario_3_claims_without_evidence_are_not_credited(): void
    {
        $task = $this->makeTask([
            'required_output' => 'Submit the monthly faculty report',
        ]);
        $assignment = $this->makeAssignment($task, ['progress_percentage' => 0]);

        $submission = $this->submit(
            $assignment,
            'I completed everything and it is all done.',
        );

        $assessment = $this->assess($assignment, $submission);

        $this->assertSame('unable_to_verify', $assessment->results->first()->status);
        $this->assertSame(0.0, (float) $assessment->calculated_progress);
        $this->assertSame(0.0, (float) $assignment->fresh()->progress_percentage);
    }

    public function test_scenario_4_incomplete_work_is_partially_credited(): void
    {
        $task = $this->makeTask([
            'required_output' => 'Prepare and submit the annual accreditation report with supporting evidence',
        ]);
        $assignment = $this->makeAssignment($task, ['progress_percentage' => 0]);

        $submission = $this->submit(
            $assignment,
            'I prepared the annual report and supporting evidence.',
        );

        $assessment = $this->assess($assignment, $submission);

        $this->assertSame('partially_completed', $assessment->results->first()->status);
        $this->assertSame(50.0, (float) $assessment->calculated_progress);
        $this->assertSame(50.0, (float) $assignment->fresh()->progress_percentage);
    }

    public function test_scenario_5_revision_request_stamps_assessment_and_keeps_progress(): void
    {
        $task = $this->makeTask(['required_output' => 'Submit the monthly faculty report']);
        $assignment = $this->makeAssignment($task, ['progress_percentage' => 0]);
        $submission = $this->submit($assignment, 'Submitted the monthly faculty report with verified totals.');
        $assessment = $this->assess($assignment, $submission);
        $assignment->update(['status' => 'submitted']);

        $reviewer = $this->userWithRole('department_head');
        (new TaskReviewService)->requestRevision($assignment, $reviewer, 'Add the sign-off page.');

        $assessment->refresh();
        $assignment->refresh();

        $this->assertSame('revision_required', $assessment->reviewer_confirmation);
        $this->assertSame($reviewer->id, $assessment->reviewed_by);
        $this->assertSame('rejected', $assignment->status);
        $this->assertSame(100.0, (float) $assignment->progress_percentage);
    }

    public function test_scenario_6_and_7_resubmission_recalculates_progress(): void
    {
        $task = $this->makeTask([
            'required_output' => 'Prepare and submit the annual accreditation report with supporting evidence',
        ]);
        $assignment = $this->makeAssignment($task, ['progress_percentage' => 0]);

        $first = $this->submit($assignment, 'I prepared the annual report and supporting evidence.', 1);
        $this->assess($assignment, $first);
        $this->assertSame(50.0, (float) $assignment->fresh()->progress_percentage);

        $second = $this->submit(
            $assignment,
            'I prepared and submitted the annual accreditation report with supporting evidence and verified exhibits.',
            2,
        );
        $resubmission = $this->assess($assignment, $second, 'task_resubmission');

        $this->assertSame(100.0, (float) $resubmission->calculated_progress);
        $this->assertSame(50.0, (float) $resubmission->previous_progress);
        $this->assertSame(100.0, (float) $assignment->fresh()->progress_percentage);
        $this->assertSame(2, TaskProgressAssessment::query()->where('task_assignment_id', $assignment->id)->count());
    }

    public function test_scenario_8_department_head_reads_the_same_authoritative_progress(): void
    {
        $task = $this->makeTask(['required_output' => 'Submit the monthly faculty report']);
        $assignment = $this->makeAssignment($task, ['progress_percentage' => 0]);
        $submission = $this->submit($assignment, 'Submitted the monthly faculty report with verified totals.');
        $this->assess($assignment, $submission);

        $head = $this->userWithRole('department_head', ['tasks.view']);
        $this->actingAs($head, 'sanctum');

        $response = $this->getJson("/api/v1/task-assignments/{$assignment->id}/assessment")
            ->assertOk()
            ->assertJsonPath('success', true);

        $expected = (float) $assignment->fresh()->progress_percentage;
        $this->assertSame($expected, (float) $response->json('data.verified_progress'));
        $this->assertSame('completed', $response->json('data.status'));
    }

    public function test_scenario_9_manual_percentage_manipulation_is_rejected(): void
    {
        $ownerUser = User::factory()->create();
        $employee = Employee::factory()->create([
            'user_id' => $ownerUser->id,
            'department_id' => $this->context()['department']->id,
            'position_id' => $this->context()['position']->id,
        ]);
        $task = $this->makeTask(['required_output' => 'Submit the monthly faculty report']);
        $assignment = $this->makeAssignment($task, [
            'employee_id' => $employee->id,
            'progress_percentage' => 35,
        ]);

        $this->expectException(ValidationException::class);

        try {
            app(EmployeePortalService::class)->updateTaskProgress($ownerUser, $assignment->id, 100);
        } finally {
            $this->assertSame(35.0, (float) $assignment->fresh()->progress_percentage);
        }
    }

    public function test_scenario_10_existing_progress_history_is_preserved(): void
    {
        $task = $this->makeTask(['required_output' => 'Submit the monthly faculty report']);
        $assignment = $this->makeAssignment($task, ['progress_percentage' => 40]);

        // Legacy/system history that predates AI assessments must never be
        // rewritten or deleted by a recalculation.
        $legacy = TaskProgress::query()->create([
            'task_id' => $task->id,
            'task_assignment_id' => $assignment->id,
            'employee_id' => $assignment->employee_id,
            'previous_percentage' => 0,
            'new_percentage' => 40,
            'status' => 'in_progress',
            'comment' => 'Historical manual update',
        ]);

        $submission = $this->submit($assignment, 'Submitted the monthly faculty report with verified totals.');
        $this->assess($assignment, $submission);

        $this->assertDatabaseHas('task_progress', [
            'id' => $legacy->id,
            'new_percentage' => 40,
            'comment' => 'Historical manual update',
            'task_progress_assessment_id' => null,
        ]);
        $this->assertSame(2, TaskProgress::query()->where('task_assignment_id', $assignment->id)->count());
    }

    public function test_ai_failure_preserves_previous_progress_instead_of_zerifying_it(): void
    {
        $task = $this->makeTask(['required_output' => 'Submit the monthly faculty report']);
        $assignment = $this->makeAssignment($task, ['progress_percentage' => 65]);
        $submission = $this->submit($assignment, 'Submitted the monthly faculty report with verified totals.');

        $this->app->bind(\App\Services\AiReports\Ai\Contracts\AiProvider::class, fn () => new class implements \App\Services\AiReports\Ai\Contracts\AiProvider
        {
            public function name(): string
            {
                return 'failing';
            }

            public function complete(string $system, string $user, \App\Services\AiReports\Ai\Contracts\AiRequest $request): \App\Services\AiReports\Ai\Contracts\AiCompletion
            {
                throw new \RuntimeException('provider offline');
            }
        });

        $assessment = $this->assess($assignment, $submission);

        $this->assertSame('system_fallback', $assessment->assessment_source);
        $this->assertSame('unable_to_verify', $assessment->status);
        $this->assertSame(65.0, (float) $assessment->calculated_progress);
        $this->assertSame(65.0, (float) $assignment->fresh()->progress_percentage);
    }

    public function test_empty_draft_save_preserves_verified_progress(): void
    {
        $task = $this->makeTask(['required_output' => 'Submit the monthly faculty report']);
        $assignment = $this->makeAssignment($task, ['progress_percentage' => 55]);

        $draft = \App\Models\Report::query()->create([
            'task_id' => $task->id,
            'employee_id' => $assignment->employee_id,
            'title' => 'Untitled draft',
            'report_type' => 'monthly',
            'reporting_period' => now()->format('Y-m'),
            'content' => '',
            'status' => 'draft',
            'version' => 1,
        ]);

        $assessment = $this->service()->assessForReport($draft, 'report_draft_save');

        $this->assertNotNull($assessment);
        $this->assertSame('unable_to_verify', $assessment->status);
        $this->assertSame(55.0, (float) $assessment->calculated_progress);
        $this->assertSame(55.0, (float) $assignment->fresh()->progress_percentage);
    }

    public function test_submission_without_new_text_falls_back_to_latest_report_evidence(): void
    {
        $task = $this->makeTask(['required_output' => 'Submit the monthly faculty report']);
        $assignment = $this->makeAssignment($task, ['progress_percentage' => 0]);

        $report = \App\Models\Report::query()->create([
            'task_id' => $task->id,
            'employee_id' => $assignment->employee_id,
            'title' => 'Monthly Faculty Report',
            'report_type' => 'monthly',
            'reporting_period' => now()->format('Y-m'),
            'content' => 'Submitted the monthly faculty report with verified enrollment totals and supporting tables.',
            'status' => 'submitted',
            'version' => 1,
            'submitted_at' => now(),
        ]);

        $submission = $this->submit($assignment, '', 1);
        $assessment = $this->service()->assess($assignment, 'task_submission', $submission, null, $this->context()['user']);

        $this->assertSame($report->id, $assessment->report_id);
        $this->assertSame(100.0, (float) $assessment->calculated_progress);
    }
}
