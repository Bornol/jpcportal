<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\TaskManagement\AssignTaskRequest;
use App\Http\Requests\TaskManagement\ReviewTaskRequest;
use App\Http\Requests\TaskManagement\SubmitTaskRequest;
use App\Http\Resources\Api\V1\TaskManagement\TaskAssignmentResource;
use App\Http\Resources\Api\V1\TaskManagement\TaskProgressResource;
use App\Http\Resources\Api\V1\TaskManagement\TaskReviewResource;
use App\Http\Resources\Api\V1\TaskManagement\TaskSubmissionResource;
use App\Models\Employee;
use App\Models\Task;
use App\Models\TaskAssignment;
use App\Models\TaskProgressAssessment;
use App\Services\TaskManagement\TaskAssignmentService;
use App\Services\TaskManagement\TaskRequirementProgressService;
use App\Services\TaskManagement\TaskReviewService;
use App\Support\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;

class TaskAssignmentController extends Controller
{
    public function __construct(
        protected TaskAssignmentService $assignmentService,
        protected TaskReviewService $reviewService,
    ) {}

    public function index(Request $request, Task $task): JsonResponse
    {
        $this->authorize('viewAny', Task::class);

        return ApiResponse::collection('Assignments retrieved successfully', TaskAssignmentResource::collection($task->assignments()->with('employee')->paginate(15)));
    }

    public function store(AssignTaskRequest $request, Task $task, TaskAssignmentService $service): JsonResponse
    {
        $this->authorize('assign', $task);
        $this->authorize('create', TaskAssignment::class);

        $employee = Employee::query()->findOrFail($request->validated()['employee_id']);
        $assignment = $service->assignEmployee($task, $employee, $request->user(), $request->validated());

        return ApiResponse::created('Assignment created successfully', new TaskAssignmentResource($assignment->load('employee')));
    }

    public function show(TaskAssignment $assignment): JsonResponse
    {
        $this->authorize('view', $assignment);

        return ApiResponse::success('Assignment retrieved successfully', new TaskAssignmentResource($assignment->load(['employee', 'task', 'submissions.attachments', 'submissions.submittedBy'])));
    }

    public function accept(TaskAssignment $assignment, TaskAssignmentService $service): JsonResponse
    {
        $this->authorize('accept', $assignment);
        $assignment = $service->acceptAssignment($assignment, $assignment->employee);

        return ApiResponse::success('Assignment accepted successfully', new TaskAssignmentResource($assignment->load('employee')));
    }

    public function start(TaskAssignment $assignment, TaskAssignmentService $service): JsonResponse
    {
        $this->authorize('start', $assignment);
        $assignment = $service->startAssignment($assignment, $assignment->employee);

        return ApiResponse::success('Assignment started successfully', new TaskAssignmentResource($assignment->load('employee')));
    }

    public function submit(SubmitTaskRequest $request, TaskAssignment $assignment, TaskAssignmentService $service): JsonResponse
    {
        $this->authorize('submit', $assignment);

        $data = $request->validated();
        $assignment = $service->submitAssignment(
            $assignment,
            $assignment->employee,
            $data['remarks'] ?? $data['notes'] ?? null,
            $this->submissionPayload($data),
            $this->uploadedFiles($request, $data['method']),
        );

        return ApiResponse::success(
            'Assignment submitted successfully',
            new TaskAssignmentResource($assignment->load(['employee', 'submissions.attachments', 'submissions.submittedBy'])),
        );
    }

    public function review(ReviewTaskRequest $request, TaskAssignment $assignment, TaskReviewService $service): JsonResponse
    {
        $this->authorize('review', $assignment);

        $decision = $request->validated()['decision'];
        $remarks = $request->validated()['remarks'];

        $review = match ($decision) {
            'approved' => $service->approve($assignment, $request->user(), $remarks),
            'rejected' => $service->reject($assignment, $request->user(), $remarks),
            'needs_revision' => $service->requestRevision($assignment, $request->user(), $remarks),
        };

        return ApiResponse::success('Review recorded successfully', new TaskReviewResource($review));
    }

    public function resubmit(SubmitTaskRequest $request, TaskAssignment $assignment, TaskAssignmentService $service): JsonResponse
    {
        $this->authorize('resubmit', $assignment);

        $data = $request->validated();
        $assignment = $service->resubmitAssignment(
            $assignment,
            $assignment->employee,
            $this->submissionPayload($data),
            $this->uploadedFiles($request, $data['method']),
        );

        return ApiResponse::success(
            'Assignment resubmitted successfully',
            new TaskAssignmentResource($assignment->load(['employee', 'submissions.attachments', 'submissions.submittedBy'])),
        );
    }

    public function submissions(TaskAssignment $assignment): JsonResponse
    {
        $this->authorize('view', $assignment);

        $submissions = $assignment->submissions()
            ->with(['attachments', 'submittedBy'])
            ->orderByDesc('version')
            ->get();

        return ApiResponse::collection(
            'Submission history retrieved successfully',
            TaskSubmissionResource::collection($submissions),
        );
    }

    public function progress(TaskAssignment $assignment): JsonResponse
    {
        $this->authorize('view', $assignment);

        return ApiResponse::collection('Progress history retrieved successfully', TaskProgressResource::collection($assignment->progress));
    }

    /**
     * Read-only AI requirement assessment for this assignment.
     *
     * The same authoritative record is returned to the owning employee, the
     * Department Head, HR and Admin according to the `view` policy.
     */
    public function assessment(TaskAssignment $assignment, TaskRequirementProgressService $service): JsonResponse
    {
        $this->authorize('view', $assignment);

        return ApiResponse::success('Requirement assessment retrieved successfully', $service->present($assignment));
    }

    /**
     * Record a reviewer confirmation/rejection for the latest AI assessment.
     */
    public function reviewAssessment(
        Request $request,
        TaskAssignment $assignment,
        TaskProgressAssessment $assessment,
        TaskRequirementProgressService $service,
    ): JsonResponse {
        $this->authorize('review', $assignment);

        abort_unless(
            (int) $assessment->task_assignment_id === (int) $assignment->id,
            404,
            'Assessment does not belong to this assignment.',
        );

        $data = $request->validate([
            'decision' => ['required', 'in:confirmed,rejected,revision_required'],
            'notes' => ['nullable', 'string', 'max:5000'],
        ]);

        return ApiResponse::success(
            'Assessment review recorded successfully',
            $service->confirm($assessment, $request->user(), $data['decision'], $data['notes'] ?? null),
        );
    }

    public function reviews(TaskAssignment $assignment): JsonResponse
    {
        $this->authorize('view', $assignment);

        return ApiResponse::collection('Reviews retrieved successfully', TaskReviewResource::collection($assignment->reviews));
    }

    /**
     * The fields persisted on the versioned submission record.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function submissionPayload(array $data): array
    {
        return [
            'method' => $data['method'],
            'url' => $data['url'] ?? null,
            'written_response' => $data['written_response'] ?? null,
            'notes' => $data['notes'] ?? null,
        ];
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<int, UploadedFile>
     */
    private function uploadedFiles(Request $request, string $method): array
    {
        if (! in_array($method, ['upload', 'folder'], true)) {
            return [];
        }

        $files = $request->file('files', []);

        return is_array($files) ? array_values($files) : [$files];
    }
}
