<?php

namespace App\Http\Controllers\Api\V1\Admin;

use App\Http\Controllers\Controller;
use App\Models\Report;
use App\Services\Admin\AdminMonitoringService;
use App\Services\AiReports\ReportAnalysisService;
use App\Support\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Task monitoring, report monitoring and the institution calendar.
 *
 *   GET /api/v1/admin/task-monitoring
 *   GET /api/v1/admin/report-monitoring
 *   GET /api/v1/admin/calendar
 *   GET /api/v1/admin/monitoring-options
 */
class AdminMonitoringController extends Controller
{
    public function __construct(
        private readonly AdminMonitoringService $service,
        private readonly ReportAnalysisService $analysis,
    ) {}

    public function tasks(Request $request): JsonResponse
    {
        $filters = $request->validate([
            'department_id' => ['nullable', 'integer', 'exists:departments,id'],
            'employee_id' => ['nullable', 'integer', 'exists:employees,id'],
            'priority' => ['nullable', 'string', 'max:20'],
            'status' => ['nullable', 'string', 'max:30'],
            'from_date' => ['nullable', 'date'],
            'to_date' => ['nullable', 'date'],
            'search' => ['nullable', 'string', 'max:120'],
            'overdue' => ['nullable', 'boolean'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
            'page' => ['nullable', 'integer', 'min:1'],
        ]);

        $paginator = $this->service->tasks($filters);

        return ApiResponse::success('Task monitoring loaded successfully.', [
            'items' => $paginator->items(),
            'summary' => $this->service->taskSummary($filters),
            'meta' => [
                'current_page' => $paginator->currentPage(),
                'last_page' => $paginator->lastPage(),
                'per_page' => $paginator->perPage(),
                'total' => $paginator->total(),
            ],
        ]);
    }

    public function reports(Request $request): JsonResponse
    {
        $filters = $request->validate([
            'department_id' => ['nullable', 'integer', 'exists:departments,id'],
            'employee_id' => ['nullable', 'integer', 'exists:employees,id'],
            'task_id' => ['nullable', 'integer', 'exists:tasks,id'],
            'status' => ['nullable', 'string', 'max:30'],
            // Legacy monitoring buttons send `late=1`; map it onto the same
            // `status=late` bucket the service already understands.
            'late' => ['nullable', 'boolean'],
            'ai_result' => ['nullable', 'string', 'in:scored,unscored'],
            'from_date' => ['nullable', 'date'],
            'to_date' => ['nullable', 'date'],
            'search' => ['nullable', 'string', 'max:120'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
            'page' => ['nullable', 'integer', 'min:1'],
        ]);

        $paginator = $this->service->reports($filters);

        return ApiResponse::success('Report monitoring loaded successfully.', [
            'items' => $paginator->items(),
            'summary' => $this->service->reportSummary($filters),
            'meta' => [
                'current_page' => $paginator->currentPage(),
                'last_page' => $paginator->lastPage(),
                'per_page' => $paginator->perPage(),
                'total' => $paginator->total(),
            ],
        ]);
    }

    /**
     * Run validation against the configured AI provider and the report's real
     * submitted content. This deliberately does not change report status,
     * approvals or submission metadata.
     */
    public function validateReport(Request $request, Report $report): JsonResponse
    {
        $this->authorize('update', $report);

        $filters = $request->validate([
            'force' => ['nullable', 'boolean'],
        ]);

        try {
            $result = $this->analysis->validate($report, (bool) ($filters['force'] ?? false));
        } catch (\Throwable $e) {
            return ApiResponse::error(
                'AI Validation Unavailable',
                ['detail' => substr($e->getMessage(), 0, 500)],
                JsonResponse::HTTP_BAD_GATEWAY,
            );
        }

        return ApiResponse::success('AI validation completed successfully.', $result);
    }

    /**
     * Genuine validation history for one monitored report.
     */
    public function validationHistory(Request $request, Report $report): JsonResponse
    {
        $this->authorize('view', $report);

        return ApiResponse::success('AI validation history loaded successfully.', [
            'report_id' => $report->id,
            'current' => $this->analysis->validation($report),
            'history' => $this->analysis->validationHistory($report),
        ]);
    }

    public function calendar(Request $request): JsonResponse
    {
        $filters = $request->validate([
            'from' => ['nullable', 'date'],
            'to' => ['nullable', 'date'],
            'department_id' => ['nullable', 'integer', 'exists:departments,id'],
            'employee_id' => ['nullable', 'integer', 'exists:employees,id'],
            'limit' => ['nullable', 'integer', 'min:1', 'max:500'],
        ]);

        return ApiResponse::success('Calendar loaded successfully.', [
            'events' => $this->service->calendar($filters),
            'sources' => $this->service->calendarSources(),
            'range' => [
                'from' => $filters['from'] ?? now()->startOfMonth()->toDateString(),
                'to' => $filters['to'] ?? now()->endOfMonth()->toDateString(),
            ],
        ]);
    }

    public function options(): JsonResponse
    {
        return ApiResponse::success('Monitoring options loaded successfully.', $this->service->options());
    }
}
