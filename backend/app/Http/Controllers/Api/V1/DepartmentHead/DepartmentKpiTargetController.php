<?php

namespace App\Http\Controllers\Api\V1\DepartmentHead;

use App\Http\Controllers\Controller;
use App\Services\Admin\AdminKpiTargetService;
use App\Services\DepartmentHead\DepartmentHeadContextService;
use App\Support\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Read-only Department Head view of the Admin KPI Target Register.
 *
 * The register lives in `employee_targets` (the same table the Admin page
 * reads). Department Heads see only rows whose employee belongs to their own
 * department; there are deliberately no write routes here so a Department Head
 * can never edit or delete an Admin-created KPI target.
 */
class DepartmentKpiTargetController extends Controller
{
    public function __construct(
        private readonly AdminKpiTargetService $service,
        private readonly DepartmentHeadContextService $context,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $filters = $request->validate([
            'department_id' => ['nullable', 'integer', 'exists:departments,id'],
            'status' => ['nullable', 'string', 'max:30', Rule::in([
                AdminKpiTargetService::STATUS_COMPLETED,
                AdminKpiTargetService::STATUS_IN_PROGRESS,
                AdminKpiTargetService::STATUS_MISSED,
                AdminKpiTargetService::STATUS_NOT_STARTED,
            ])],
            'search' => ['nullable', 'string', 'max:120'],
            'from_date' => ['nullable', 'date'],
            'to_date' => ['nullable', 'date'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
            'page' => ['nullable', 'integer', 'min:1'],
        ]);

        $department = $this->context->resolveDepartment(
            $request->user(),
            isset($filters['department_id']) ? (int) $filters['department_id'] : null,
        );

        $paginator = $this->service->paginateForDepartment($department->id, $filters);

        return ApiResponse::success('Department KPI targets loaded successfully.', [
            'department' => ['id' => $department->id, 'name' => $department->name],
            'summary' => $this->service->summaryForDepartment($department->id, $filters),
            'items' => $paginator->items(),
            'meta' => [
                'current_page' => $paginator->currentPage(),
                'last_page' => $paginator->lastPage(),
                'per_page' => $paginator->perPage(),
                'total' => $paginator->total(),
                'from' => $paginator->firstItem(),
                'to' => $paginator->lastItem(),
            ],
        ]);
    }

    public function show(Request $request, int $target): JsonResponse
    {
        $department = $this->context->resolveDepartment($request->user());
        $detail = $this->service->detailForDepartment($department->id, $target);

        if ($detail === null) {
            return ApiResponse::error('KPI target not found in your department.', null, JsonResponse::HTTP_NOT_FOUND);
        }

        return ApiResponse::success('KPI target loaded successfully.', $detail);
    }
}
