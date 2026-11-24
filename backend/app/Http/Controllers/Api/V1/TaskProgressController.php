<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\TaskManagement\UpdateTaskProgressRequest;
use App\Http\Resources\Api\V1\TaskManagement\TaskProgressResource;
use App\Models\TaskAssignment;
use App\Services\TaskManagement\TaskProgressService;

// `TaskProgressService` remains the read/service layer for history; the write
// path is intentionally not invoked from HTTP requests.
use App\Support\ApiResponse;
use Illuminate\Http\JsonResponse;

class TaskProgressController extends Controller
{
    public function __construct(
        protected TaskProgressService $service,
    ) {}

    /**
     * Manual progress updates are permanently disabled.
     *
     * Progress is calculated by the backend from validated requirements and
     * submitted evidence. The route is kept so older clients receive an
     * explicit, auditable rejection instead of silently writing a percentage.
     */
    public function store(UpdateTaskProgressRequest $request, TaskAssignment $assignment): JsonResponse
    {
        $this->authorize('progress', $assignment);

        return ApiResponse::validationError(
            'Progress is calculated automatically from validated requirements and submitted evidence; manual updates are not allowed.',
            ['percentage' => ['Manual progress updates are disabled.']],
        );
    }

    public function index(TaskAssignment $assignment): JsonResponse
    {
        $this->authorize('view', $assignment);

        return ApiResponse::collection('Progress history retrieved successfully', TaskProgressResource::collection($assignment->progress));
    }
}
