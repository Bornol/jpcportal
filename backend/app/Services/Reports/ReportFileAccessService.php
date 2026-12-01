<?php

namespace App\Services\Reports;

use App\Models\Report;
use App\Models\User;
use App\Services\DepartmentHead\DepartmentHeadContextService;
use App\Support\ApiResponse;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Single authorized file path for report attachments.
 *
 * The caller is authenticated by the route middleware, then the existing
 * ReportPolicy decides whether the report itself may be viewed. Department
 * Heads are additionally confined to their own department, and the file must
 * belong to the exact report in the URL. Nothing here creates a public URL.
 */
class ReportFileAccessService
{
    public function __construct(
        private readonly DepartmentHeadContextService $departmentContext,
    ) {}

    public function response(
        User $user,
        Report $report,
        int $fileId,
        bool $download = false,
    ): StreamedResponse|JsonResponse {
        try {
            Gate::forUser($user)->authorize('view', $report);
        } catch (AuthorizationException) {
            return ApiResponse::error('You are not authorized to view this attachment.', status: 403);
        }

        // The policy allows management roles broadly; a Department Head's
        // portal stays limited to reports from their own department.
        if ($user->hasRole('department_head') && ! $user->hasRole('admin')) {
            $department = $this->departmentContext->resolveDepartment($user);
            $this->departmentContext->authorizeReport($department, $report);
        }

        $file = $report->files()->whereKey($fileId)->first();

        if (! $file) {
            return ApiResponse::error('Attachment not found for this report.', status: 404);
        }

        $diskName = $file->storage_disk ?: config('filesystems.default', 'public');

        if (! config("filesystems.disks.{$diskName}")) {
            return ApiResponse::error('Attachment file not found.', status: 404);
        }

        $disk = Storage::disk($diskName);
        $path = $file->file_path ?: $file->stored_filename;

        if (! $path || ! $disk->exists($path)) {
            return ApiResponse::error('Attachment file not found.', status: 404);
        }

        $headers = [
            'Content-Type' => $disk->mimeType($path) ?: ($file->mime_type ?: 'application/octet-stream'),
            'Cache-Control' => 'no-store, private',
        ];

        return $disk->response(
            $path,
            $file->original_filename ?: ($file->file_name ?? $file->original_name ?? 'attachment'),
            $headers,
            $download ? 'attachment' : 'inline',
        );
    }
}
