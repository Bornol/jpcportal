<?php

namespace App\Http\Controllers\Api\V1\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\AdminKpiTargetRequest;
use App\Services\Admin\AdminKpiTargetService;
use App\Services\Hr\HrTargetService;
use App\Support\ApiResponse;
use DomainException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Admin KPI & Target management.
 *
 * Reads return the summary cards, paginated register and toolbar options in a
 * single request. Writes reuse the existing HR target service — the row shape
 * and lifecycle live in `employee_targets`, so Admin and HR must not grow two
 * divergent write implementations. Admin-only access is enforced by the
 * `role:admin` route group plus the `targets.create` / `targets.update`
 * permissions on the write routes.
 */
class AdminKpiTargetController extends Controller
{
    public function __construct(
        private readonly AdminKpiTargetService $service,
        private readonly HrTargetService $writer,
    ) {}

    /**
     * GET /api/v1/admin/kpi-targets
     */
    public function __invoke(Request $request): JsonResponse
    {
        $filters = $request->validate([
            'employee_id' => ['nullable', 'integer', 'exists:employees,id'],
            'department_id' => ['nullable', 'integer', 'exists:departments,id'],
            'academic_year_id' => ['nullable', 'integer', 'exists:academic_years,id'],
            'status' => ['nullable', 'string', 'max:30', Rule::in([
                AdminKpiTargetService::STATUS_COMPLETED,
                AdminKpiTargetService::STATUS_IN_PROGRESS,
                AdminKpiTargetService::STATUS_MISSED,
                AdminKpiTargetService::STATUS_NOT_STARTED,
            ])],
            'from_date' => ['nullable', 'date'],
            'to_date' => ['nullable', 'date'],
            'search' => ['nullable', 'string', 'max:120'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
            'page' => ['nullable', 'integer', 'min:1'],
        ]);

        return ApiResponse::success('KPI targets loaded successfully.', $this->dashboardPayload($filters));
    }

    /**
     * GET /api/v1/admin/kpi-targets/{target}
     */
    public function show(int $target): JsonResponse
    {
        $detail = $this->service->detail($target);

        if ($detail === null) {
            return ApiResponse::error('KPI target not found.', null, JsonResponse::HTTP_NOT_FOUND);
        }

        return ApiResponse::success('KPI target loaded successfully.', $detail);
    }

    /**
     * POST /api/v1/admin/kpi-targets
     */
    public function store(AdminKpiTargetRequest $request): JsonResponse
    {
        $data = $request->validated();
        $context = $this->service->resolveWriteContext($data, $request->user());

        $target = $this->writer->create([
            ...$data,
            'annual_plan_id' => $context['annual_plan_id'],
            'employee_id' => $context['employee_id'],
            'status' => $data['status'] ?? AdminKpiTargetService::STATUS_ACTIVE,
        ], $request->user());

        return ApiResponse::success('KPI target created successfully.', $target, 201);
    }

    /**
     * PUT /api/v1/admin/kpi-targets/{target}
     */
    public function update(AdminKpiTargetRequest $request, int $target): JsonResponse
    {
        $data = $request->validated();
        $context = $this->service->resolveWriteContext($data, $request->user(), $target);

        try {
            $updated = $this->writer->update($target, [
                ...$data,
                'annual_plan_id' => $context['annual_plan_id'],
                'employee_id' => $context['employee_id'],
            ], $request->user());
        } catch (DomainException $exception) {
            return ApiResponse::error($exception->getMessage(), null, JsonResponse::HTTP_NOT_FOUND);
        }

        return ApiResponse::success('KPI target updated successfully.', $updated);
    }

    /**
     * Shared read payload for the list endpoint (also used after mutations by
     * the frontend, which re-fetches instead of patching client state).
     *
     * @param  array<string, mixed>  $filters
     * @return array<string, mixed>
     */
    private function dashboardPayload(array $filters): array
    {
        $paginator = $this->service->paginate($filters);

        return [
            'summary' => $this->service->summary($filters),
            'items' => $paginator->items(),
            'meta' => [
                'current_page' => $paginator->currentPage(),
                'last_page' => $paginator->lastPage(),
                'per_page' => $paginator->perPage(),
                'total' => $paginator->total(),
                'from' => $paginator->firstItem(),
                'to' => $paginator->lastItem(),
            ],
            'options' => $this->service->options(),
        ];
    }
}
