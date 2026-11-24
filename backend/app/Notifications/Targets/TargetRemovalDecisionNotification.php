<?php

namespace App\Notifications\Targets;

use App\Models\EmployeeTargetRemovalRequest;
use App\Models\User;
use App\Notifications\Tasks\JpcNotification;

class TargetRemovalDecisionNotification extends JpcNotification
{
    public function __construct(
        protected EmployeeTargetRemovalRequest $removalRequest,
        protected User $recipient,
    ) {}

    public function toJpcDatabase(object $notifiable): array
    {
        $target = $this->removalRequest->target;
        $snapshot = $this->removalRequest->target_snapshot ?? [];
        $targetTitle = $target?->title
            ?? ($snapshot['title'] ?? 'your KPI target');
        $approved = $this->removalRequest->status === EmployeeTargetRemovalRequest::STATUS_APPROVED;

        return [
            'type' => $approved ? 'target_removal_approved' : 'target_removal_rejected',
            'title' => $approved ? 'KPI target removal approved' : 'KPI target removal rejected',
            'message' => $approved
                ? "Your removal request for \"{$targetTitle}\" was approved. The target has been archived."
                : "Your removal request for \"{$targetTitle}\" was rejected."
                    .($this->removalRequest->review_remarks ? ' Remarks: '.$this->removalRequest->review_remarks : ''),
            'data' => [
                'removal_request_id' => $this->removalRequest->id,
                'employee_target_id' => $this->removalRequest->employee_target_id,
                'target_title' => $targetTitle,
                'status' => $this->removalRequest->status,
                'review_remarks' => $this->removalRequest->review_remarks,
                'reviewed_by' => $this->removalRequest->reviewed_by,
                'reviewed_at' => $this->removalRequest->reviewed_at?->toIso8601String(),
            ],
            'priority' => 'normal',
            'task_id' => null,
            'reminder_days' => null,
        ];
    }
}
