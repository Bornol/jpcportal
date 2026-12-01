<?php

namespace App\Http\Controllers\Api\V1\Admin;

use App\Http\Controllers\Controller;
use App\Services\Admin\AdminAiOcrMonitoringService;
use App\Services\Admin\AdminInsightService;
use App\Support\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class AdminAiMonitoringController extends Controller
{
    public function __construct(
        private readonly AdminAiOcrMonitoringService $aiService,
        private readonly AdminInsightService $insightService,
    ) {}

    public function status(): JsonResponse
    {
        $data = $this->aiService->getAiStatus();
        $monitoring = $this->insightService->monitoring();

        // Provider/model status, connection state, request history and recorded
        // error messages come from real AI tables, never from sample values.
        $data['provider_status'] = $monitoring['provider_status'];
        $data['request_history'] = $monitoring['request_history'];
        $data['insight_history'] = $monitoring['insight_history'];
        $data['error_logs'] = $monitoring['error_logs'];
        $data['counts'] = $monitoring['counts'];
        $data['latest_executive_insight'] = $monitoring['latest_executive_insight'];

        return ApiResponse::success('AI pipeline status loaded successfully.', $data);
    }

    public function ocr(): JsonResponse
    {
        $data = $this->aiService->getOcrList();

        return ApiResponse::success('OCR processing documents loaded successfully.', $data);
    }

    public function retry(Request $request, int $id): JsonResponse
    {
        $res = $this->aiService->retryJob($request->user(), $id);

        return ApiResponse::success('Processing retry initiated.', $res);
    }
}
