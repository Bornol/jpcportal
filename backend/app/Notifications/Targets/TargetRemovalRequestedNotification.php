<?php

namespace App\Notifications\Targets;

use App\Models\EmployeeTargetRemovalRequest;
use App\Models\User;
use App\Notifications\Tasks\JpcNotification;

class TargetRemovalRequestedNotification extends JpcNotification
{
    public function __construct(
        protected EmployeeTargetRemovalRequest $removalRequest,
        protected User $recipient,
    ) {}

    public function toJpcDatabase(object $notifiable): array
    {
        $target = $this->removalRequest->target;
        $employeeName = $this->removalRequest->employee?->full_name ?? 'An employee';
        $targetTitle = $target?->title ?? 'a KPI target';

        return [
            'type' => 'target_removal_requested',
            'title' => 'KPI target removal requested',
            'message' => "{$employeeName} requested removal of the KPI target \"{$targetTitle}\".",
            'data' => [
                'removal_request_id' => $this->removalRequest->id,
                'employee_target_id' => $this->removalRequest->employee_target_id,
                'target_title' => $targetTitle,
                'employee_id' => $this->removalRequest->employee_id,
                'employee_name' => $employeeName,
                'department_id' => $this->removalRequest->department_id,
                'removal_reason' => $this->removalRequest->removal_reason,
                'status' => $this->removalRequest->status,
            ],
            'priority' => 'normal',
            'task_id' => null,
            'reminder_days' => null,
        ];
    }
}
