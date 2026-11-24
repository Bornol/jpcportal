<?php

namespace App\Http\Controllers\Api\V1\Employee;

use App\Http\Controllers\Controller;
use App\Services\Targets\EmployeeTargetRemovalService;
use App\Support\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * KPI target removal requests — employee side.
 *
 * The employee resolves from the authenticated user; a target that is not the
 * caller's is answered as 404 by the service. Employees can never delete a
 * target directly — only submit, list and cancel their own pending requests.
 */
class EmployeeTargetRemovalController extends Controller
{
    public function __construct(private readonly EmployeeTargetRemovalService $removalService) {}

    public function index(Request $request, int $target): JsonResponse
    {
        return ApiResponse::success(
            'Removal requests loaded',
            $this->removalService->forTarget($request->user(), $target)
        );
    }

    public function store(Request $request, int $target): JsonResponse
    {
        $validated = $request->validate([
            'removal_reason' => ['required', 'string', 'min:10', 'max:2000'],
        ]);

        return ApiResponse::created(
            'Removal request submitted for Department Head approval',
            $this->removalService->requestRemoval(
                $request->user(),
                $target,
                trim($validated['removal_reason']),
            )
        );
    }

    public function cancel(Request $request, int $removalRequest): JsonResponse
    {
        return ApiResponse::success(
            'Removal request cancelled',
            $this->removalService->cancel($request->user(), $removalRequest)
        );
    }
}
