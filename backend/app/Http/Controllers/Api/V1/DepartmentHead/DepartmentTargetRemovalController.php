<?php

namespace App\Http\Controllers\Api\V1\DepartmentHead;

use App\Http\Controllers\Controller;
use App\Services\Targets\EmployeeTargetRemovalService;
use App\Support\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * KPI target removal requests — Department Head review side.
 *
 * Every request is scoped by EmployeeTargetRemovalService to the head's own
 * department (admins may select a department). Cross-department review is
 * rejected by the policy/server, never by frontend hiding alone.
 */
class DepartmentTargetRemovalController extends Controller
{
    public function __construct(private readonly EmployeeTargetRemovalService $removalService) {}

    public function index(Request $request): JsonResponse
    {
        $request->validate([
            'department_id' => ['nullable', 'integer', 'exists:departments,id'],
            'status' => ['nullable', 'in:all,pending,approved,rejected,cancelled'],
            'search' => ['nullable', 'string', 'max:200'],
        ]);

        return ApiResponse::success(
            'Removal requests loaded',
            $this->removalService->listForDepartment(
                $request->user(),
                $request->only(['department_id', 'status', 'search']),
            )
        );
    }

    public function show(Request $request, int $removalRequest): JsonResponse
    {
        return ApiResponse::success(
            'Removal request loaded',
            $this->removalService->show($request->user(), $removalRequest)
        );
    }

    public function approve(Request $request, int $removalRequest): JsonResponse
    {
        $validated = $request->validate([
            'review_remarks' => ['nullable', 'string', 'max:2000'],
        ]);

        return ApiResponse::success(
            'Removal approved; the target was archived',
            $this->removalService->approve(
                $request->user(),
                $removalRequest,
                isset($validated['review_remarks']) ? trim($validated['review_remarks']) : null,
            )
        );
    }

    public function reject(Request $request, int $removalRequest): JsonResponse
    {
        $validated = $request->validate([
            'review_remarks' => ['required', 'string', 'min:3', 'max:2000'],
        ]);

        return ApiResponse::success(
            'Removal request rejected; the target remains active',
            $this->removalService->reject(
                $request->user(),
                $removalRequest,
                $validated['review_remarks'],
            )
        );
    }
}
