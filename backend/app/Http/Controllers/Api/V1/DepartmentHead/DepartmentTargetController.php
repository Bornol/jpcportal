<?php

namespace App\Http\Controllers\Api\V1\DepartmentHead;

use App\Http\Controllers\Controller;
use App\Services\DepartmentHead\DepartmentTargetService;
use App\Support\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class DepartmentTargetController extends Controller
{
    public function __construct(
        private readonly DepartmentTargetService $targetService
    ) {}

    public function index(Request $request): JsonResponse
    {
        $filters = $request->only(['department_id', 'status']);
        $targets = $this->targetService->listTargets($request->user(), $filters);

        return ApiResponse::success('Department targets loaded successfully.', $targets);
    }

    public function options(Request $request): JsonResponse
    {
        $request->validate([
            'department_id' => ['nullable', 'integer', 'exists:departments,id'],
        ]);

        return ApiResponse::success(
            'Department target options loaded successfully.',
            $this->targetService->options($request->user(), $request->integer('department_id') ?: null),
        );
    }

    public function store(Request $request): JsonResponse
    {
        $data = $this->validatePayload($request, true);
        $target = $this->targetService->createTarget($request->user(), $data);

        return ApiResponse::success('Department target created successfully.', $target, 201);
    }

    public function show(Request $request, int $target): JsonResponse
    {
        return ApiResponse::success(
            'Department target loaded successfully.',
            $this->targetService->showTarget($request->user(), $target),
        );
    }

    public function update(Request $request, int $target): JsonResponse
    {
        $data = $this->validatePayload($request, false);

        return ApiResponse::success(
            'Department target updated successfully.',
            $this->targetService->updateTarget($request->user(), $target, $data),
        );
    }

    public function destroy(Request $request, int $target): JsonResponse
    {
        $this->targetService->deleteTarget($request->user(), $target);

        return ApiResponse::success('Department target removed successfully.', null);
    }

    public function assign(Request $request, int $target): JsonResponse
    {
        $validated = $request->validate([
            'employee_ids' => ['required', 'array', 'min:1'],
            'employee_ids.*' => ['integer', 'distinct', 'exists:employees,id'],
        ]);

        $result = $this->targetService->assignEmployees(
            $request->user(),
            $target,
            $validated['employee_ids'],
        );

        return ApiResponse::success('Employees assigned to the department target successfully.', $result);
    }

    public function linkTask(Request $request, int $target): JsonResponse
    {
        $validated = $request->validate([
            'task_id' => ['required', 'integer', 'exists:tasks,id'],
        ]);

        return ApiResponse::success(
            'Deliverable linked to the department target successfully.',
            $this->targetService->linkTask($request->user(), $target, (int) $validated['task_id']),
        );
    }

    public function unlinkTask(Request $request, int $target, int $task): JsonResponse
    {
        return ApiResponse::success(
            'Deliverable unlinked from the department target successfully.',
            $this->targetService->unlinkTask($request->user(), $target, $task),
        );
    }

    /**
     * @return array<string, mixed>
     */
    private function validatePayload(Request $request, bool $creating): array
    {
        $required = $creating ? 'required' : 'sometimes';

        return $request->validate([
            'department_id' => ['nullable', 'integer', 'exists:departments,id'],
            'department_plan_id' => ['nullable', 'integer', 'exists:department_plans,id'],
            'target_name' => [$required, 'string', 'max:200'],
            'target_description' => ['nullable', 'string', 'max:5000'],
            'target_value' => ['nullable', 'numeric', 'min:0'],
            'unit' => ['nullable', 'string', 'max:50'],
            'start_date' => ['nullable', 'date'],
            'end_date' => ['nullable', 'date', 'after_or_equal:start_date'],
            'status' => ['nullable', 'in:draft,active,completed'],
        ]);
    }
}
