<?php

namespace App\Policies;

use App\Models\CalendarEvent;
use App\Models\User;

/**
 * Authorization for institution-managed calendar events.
 *
 * The unified service also enforces these rules at write time; the policy keeps
 * them discoverable for `Gate`-based checks and future callers.
 */
class CalendarEventPolicy
{
    public function view(User $user, CalendarEvent $event): bool
    {
        return $user->hasPermission('calendar.view');
    }

    public function create(User $user): bool
    {
        return $user->hasPermission('calendar.manage');
    }

    public function update(User $user, CalendarEvent $event): bool
    {
        if (! $user->hasPermission('calendar.manage')) {
            return false;
        }

        if ($user->roleName() === 'admin') {
            return true;
        }

        $categories = match ($user->roleName()) {
            'hr' => ['hr_activity', 'meeting'],
            'department_head' => ['meeting', 'department_activity'],
            default => [],
        };

        if (! in_array($event->category, $categories, true)) {
            return false;
        }

        if ($user->roleName() === 'hr') {
            return true;
        }

        return $event->created_by === $user->id
            && $event->department_id === $user->employee?->department_id;
    }

    public function delete(User $user, CalendarEvent $event): bool
    {
        return $this->update($user, $event);
    }
}
