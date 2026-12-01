<?php

namespace App\Services\Calendar;

use App\Models\Announcement;
use App\Models\CalendarEvent;
use App\Models\Department;
use App\Models\Employee;
use App\Models\Report;
use App\Models\TaskAssignment;
use App\Models\User;
use App\Services\ActivityLogs\ActivityLogService;
use Carbon\Carbon;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Builder;

/**
 * Single source of truth for the unified school calendar.
 *
 * Institution-managed events live in `calendar_events`; tasks, announcements
 * and report deadlines remain in their existing tables and are merged here so
 * every role sees the same DTO, colours, filters and navigation.
 */
class UnifiedCalendarService
{
    /** Category groups used by the shared filter bar. */
    public const FILTER_GROUPS = [
        'all' => 'All Events',
        'school' => 'School Events',
        'holidays' => 'Holidays',
        'tasks' => 'Tasks & Deadlines',
        'meetings' => 'Meetings',
        'announcements' => 'Announcements',
        'academic' => 'Academic Activities',
        'hr' => 'HR Activities',
        'department' => 'Department Activities',
    ];

    /** Event categories that a department head may manage. */
    private const HEAD_MANAGED = ['meeting', 'department_activity'];

    /** Event categories that HR may manage. */
    private const HR_MANAGED = ['hr_activity', 'meeting'];

    public function __construct(private readonly ActivityLogService $activityLog) {}

    /**
     * @param  array<string, mixed>  $filters
     * @return array<string, mixed>
     */
    public function events(User $user, array $filters): array
    {
        // The school's configured timezone is authoritative for "this month"
        // and for publish-window checks, so the calendar never drifts a day at
        // the month boundary when the server runs in UTC.
        $timezone = $this->timezone();

        $from = Carbon::parse($filters['from'] ?? now($timezone)->startOfMonth())->toDateString();
        $to = Carbon::parse($filters['to'] ?? now($timezone)->endOfMonth())->toDateString();

        if (Carbon::parse($to)->lt(Carbon::parse($from))) {
            [$from, $to] = [$to, $from];
        }

        $events = array_merge(
            $this->institutionEvents($user, $filters, $from, $to),
            $this->taskEvents($user, $filters, $from, $to),
            $this->announcementEvents($user, $filters, $from, $to),
            $this->reportEvents($user, $filters, $from, $to),
        );

        $events = array_values(array_filter(
            $events,
            fn (array $event) => $this->matchesGroup($event['category'], $filters['category'] ?? null)
                && $this->matchesStatus($event, $filters['status'] ?? null)
                && $this->matchesPriority($event, $filters['priority'] ?? null),
        ));

        usort($events, function (array $a, array $b): int {
            return [$a['start_date'], $a['start_time'] ?? '00:00', $a['title']]
                <=> [$b['start_date'], $b['start_time'] ?? '00:00', $b['title']];
        });

        return [
            'events' => $events,
            'meta' => [
                'from' => $from,
                'to' => $to,
                'count' => count($events),
                'timezone' => $timezone,
            ],
            'filters' => $this->filterOptions($user),
        ];
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public function create(User $user, array $data): CalendarEvent
    {
        $this->assertCanManageCategory($user, (string) $data['category']);

        $departmentId = $this->resolveDepartmentId($user, $data['department_id'] ?? null);
        $category = (string) $data['category'];

        $event = CalendarEvent::query()->create([
            'title' => $data['title'],
            'description' => $data['description'] ?? null,
            'category' => $category,
            'start_date' => $data['start_date'],
            'end_date' => $data['end_date'] ?? null,
            'start_time' => $data['start_time'] ?? null,
            'end_time' => $data['end_time'] ?? null,
            'all_day' => (bool) ($data['all_day'] ?? true),
            'location' => $data['location'] ?? null,
            'organizer' => $data['organizer'] ?? $user->name,
            'department_id' => $departmentId,
            'audience_type' => $data['audience_type'] ?? 'all',
            'audience_id' => $data['audience_id'] ?? null,
            'status' => $this->resolveStatus($user, $data['status'] ?? 'published'),
            'created_by' => $user->id,
        ]);

        $this->activityLog->log($user, 'calendar.event_created', $event, 'Calendar event created: '.$event->title, [
            'category' => $event->category,
            'department_id' => $event->department_id,
        ]);

        return $event->fresh(['department', 'creator']);
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public function update(User $user, CalendarEvent $event, array $data): CalendarEvent
    {
        $this->assertCanModify($user, $event);

        if (isset($data['category'])) {
            $this->assertCanManageCategory($user, (string) $data['category']);
        }

        $event->fill([
            'title' => $data['title'] ?? $event->title,
            'description' => array_key_exists('description', $data) ? $data['description'] : $event->description,
            'category' => $data['category'] ?? $event->category,
            'start_date' => $data['start_date'] ?? $event->start_date,
            'end_date' => array_key_exists('end_date', $data) ? $data['end_date'] : $event->end_date,
            'start_time' => array_key_exists('start_time', $data) ? $data['start_time'] : $event->start_time,
            'end_time' => array_key_exists('end_time', $data) ? $data['end_time'] : $event->end_time,
            'all_day' => array_key_exists('all_day', $data) ? (bool) $data['all_day'] : $event->all_day,
            'location' => array_key_exists('location', $data) ? $data['location'] : $event->location,
            'organizer' => array_key_exists('organizer', $data) ? $data['organizer'] : $event->organizer,
            'status' => isset($data['status']) ? $this->resolveStatus($user, (string) $data['status']) : $event->status,
        ]);

        if (array_key_exists('department_id', $data)) {
            $event->department_id = $this->resolveDepartmentId($user, $data['department_id']);
        }

        if (array_key_exists('audience_type', $data)) {
            $event->audience_type = $data['audience_type'];
            $event->audience_id = $data['audience_id'] ?? null;
        }

        $event->save();

        $this->activityLog->log($user, 'calendar.event_updated', $event, 'Calendar event updated: '.$event->title, [
            'category' => $event->category,
            'department_id' => $event->department_id,
        ]);

        return $event->fresh(['department', 'creator']);
    }

    public function delete(User $user, CalendarEvent $event): void
    {
        $this->assertCanModify($user, $event);

        $event->delete();

        $this->activityLog->log($user, 'calendar.event_deleted', null, 'Calendar event deleted: '.$event->title, [
            'category' => $event->category,
            'department_id' => $event->department_id,
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    public function filterOptions(User $user): array
    {
        $role = $user->roleName();
        $employee = $user->employee;
        $isManager = in_array($role, ['admin', 'hr', 'department_head'], true);

        $departments = [];
        if (in_array($role, ['admin', 'hr'], true)) {
            $departments = Department::query()->orderBy('name')->get(['id', 'name'])
                ->map(fn (Department $d) => ['id' => $d->id, 'name' => $d->name])->all();
        } elseif ($role === 'department_head' && $employee?->department_id) {
            $departments = Department::query()->whereKey($employee->department_id)->get(['id', 'name'])
                ->map(fn (Department $d) => ['id' => $d->id, 'name' => $d->name])->all();
        }

        $employees = [];
        if ($isManager) {
            $employees = Employee::query()
                ->when($role === 'department_head', fn (Builder $q) => $q->where('department_id', $employee?->department_id))
                ->with('department:id,name')
                ->orderBy('last_name')
                ->get(['id', 'first_name', 'middle_name', 'last_name', 'suffix', 'employee_number', 'department_id'])
                ->map(fn (Employee $e) => [
                    'id' => $e->id,
                    'name' => $e->full_name,
                    'employee_number' => $e->employee_number,
                    'department_id' => $e->department_id,
                    'department' => $e->department?->name,
                ])->all();
        }

        return [
            'groups' => self::FILTER_GROUPS,
            'categories' => CalendarEvent::CATEGORIES,
            'departments' => $departments,
            'employees' => $employees,
            'statuses' => ['published', 'draft', 'cancelled', 'assigned', 'accepted', 'in_progress', 'submitted', 'completed', 'rejected'],
            'priorities' => ['low', 'medium', 'high', 'urgent'],
            'can_manage' => $this->canManageAny($user),
            'manageable_categories' => $this->manageableCategories($user),
        ];
    }

    /**
     * Present one institution event using the shared calendar DTO.
     *
     * @return array<string, mixed>
     */
    public function present(User $user, CalendarEvent $event): array
    {
        $event->loadMissing(['department:id,name', 'creator:id,name']);

        return $this->presentCalendarEvent($user, $event);
    }

    /**
     * @param  array<string, mixed>  $filters
     * @return list<array<string, mixed>>
     */
    private function institutionEvents(User $user, array $filters, string $from, string $to): array
    {
        $role = $user->roleName();
        $employee = $user->employee;

        $query = CalendarEvent::query()
            ->with(['department:id,name', 'creator:id,name'])
            ->visibleTo($user)
            ->overlapping($from, $to);

        if (in_array($role, ['admin', 'hr'], true) && ! empty($filters['department_id'])) {
            $query->where('department_id', (int) $filters['department_id']);
        } elseif ($role === 'department_head' && $employee?->department_id) {
            $query->where(function (Builder $q) use ($employee) {
                $q->whereNull('department_id')->orWhere('department_id', $employee->department_id);
            });
        } elseif ($role === 'employee' && $employee?->department_id) {
            $query->where(function (Builder $q) use ($employee) {
                $q->whereNull('department_id')->orWhere('department_id', $employee->department_id);
            });
        }

        return $query->orderBy('start_date')->limit(1000)->get()
            ->map(fn (CalendarEvent $event) => $this->presentCalendarEvent($user, $event))
            ->values()->all();
    }

    /**
     * @param  array<string, mixed>  $filters
     * @return list<array<string, mixed>>
     */
    private function taskEvents(User $user, array $filters, string $from, string $to): array
    {
        $role = $user->roleName();
        $employee = $user->employee;

        $query = TaskAssignment::query()
            ->with([
                'task:id,title,description,priority,status,start_date,due_date,completed_at,department_id',
                'task.department:id,name',
                'employee:id,user_id,first_name,middle_name,last_name,suffix,department_id',
                'employee.department:id,name',
                'submissions' => fn ($q) => $q->latest('version')->limit(1),
            ])
            ->where(function (Builder $q) use ($from, $to) {
                $q->where(fn (Builder $inner) => $inner
                    ->whereDate('task_assignments.start_date', '>=', $from)
                    ->whereDate('task_assignments.start_date', '<=', $to))
                    ->orWhere(fn (Builder $inner) => $inner
                        ->whereDate('task_assignments.due_date', '>=', $from)
                        ->whereDate('task_assignments.due_date', '<=', $to))
                    ->orWhereHas('task', fn (Builder $t) => $t->where(fn (Builder $d) => $d
                        ->where(fn (Builder $inner) => $inner
                            ->whereDate('tasks.start_date', '>=', $from)
                            ->whereDate('tasks.start_date', '<=', $to))
                        ->orWhere(fn (Builder $inner) => $inner
                            ->whereDate('tasks.due_date', '>=', $from)
                            ->whereDate('tasks.due_date', '<=', $to))));
            });

        if ($role === 'employee') {
            if (! $employee) {
                return [];
            }
            $query->where('employee_id', $employee->id);
        } elseif ($role === 'department_head') {
            $departmentId = $employee?->department_id;
            $query->where(function (Builder $q) use ($departmentId) {
                $q->whereHas('employee', fn (Builder $e) => $e->where('department_id', $departmentId))
                    ->orWhereHas('task', fn (Builder $t) => $t->where('department_id', $departmentId));
            });
        } elseif (! empty($filters['employee_id'])) {
            $query->where('employee_id', (int) $filters['employee_id']);
        }

        if (in_array($role, ['admin', 'hr'], true) && ! empty($filters['department_id'])) {
            $departmentId = (int) $filters['department_id'];
            $query->where(function (Builder $q) use ($departmentId) {
                $q->whereHas('employee', fn (Builder $e) => $e->where('department_id', $departmentId))
                    ->orWhereHas('task', fn (Builder $t) => $t->where('department_id', $departmentId));
            });
        }

        $events = [];
        $fromDate = Carbon::parse($from)->startOfDay();
        $toDate = Carbon::parse($to)->endOfDay();

        foreach ($query->limit(500)->get() as $assignment) {
            $task = $assignment->task;
            $start = $assignment->start_date ?? $task?->start_date;
            $due = $assignment->due_date ?? $task?->due_date;
            $submission = $assignment->submissions->first();
            $base = [
                'source' => 'task',
                'title' => $task?->title ?? 'Untitled Task',
                'description' => $task?->description,
                'employee' => $assignment->employee?->full_name,
                'department' => $assignment->employee?->department?->name ?? $task?->department?->name,
                'department_id' => $assignment->employee?->department_id ?? $task?->department_id,
                'status' => $assignment->status,
                'priority' => $task?->priority,
                'progress' => (float) ($assignment->progress_percentage ?? 0),
                'submission_status' => $submission ? 'submitted' : 'not_submitted',
                'completed_at' => $this->iso($assignment->completed_at ?? $task?->completed_at),
                'task_start_date' => $task?->start_date ? Carbon::parse($task->start_date)->toDateString() : null,
                'task_due_date' => $task?->due_date ? Carbon::parse($task->due_date)->toDateString() : null,
                'assignment_start_date' => $assignment->start_date ? Carbon::parse($assignment->start_date)->toDateString() : null,
                'assignment_due_date' => $assignment->due_date ? Carbon::parse($assignment->due_date)->toDateString() : null,
                'task_status' => $task?->status,
                'related_task_id' => $task?->id,
                'link' => $this->taskLink($user, $task?->id),
            ];

            if ($start && Carbon::parse($start)->betweenIncluded($fromDate, $toDate)) {
                $events[] = array_merge($base, [
                    'id' => 'task-'.$assignment->id.'-start',
                    'category' => 'task_start',
                    'category_label' => 'Task Start Date',
                    'start_date' => Carbon::parse($start)->toDateString(),
                    'end_date' => null,
                    'start_time' => null,
                    'end_time' => null,
                    'all_day' => true,
                    'location' => null,
                    'organizer' => $assignment->employee?->department?->name,
                    'editable' => false,
                    'can_delete' => false,
                ]);
            }

            if ($due && Carbon::parse($due)->betweenIncluded($fromDate, $toDate)) {
                $events[] = array_merge($base, [
                    'id' => 'task-'.$assignment->id.'-deadline',
                    'category' => 'task_deadline',
                    'category_label' => 'Task Deadline',
                    'start_date' => Carbon::parse($due)->toDateString(),
                    'end_date' => null,
                    'start_time' => null,
                    'end_time' => null,
                    'all_day' => true,
                    'location' => null,
                    'organizer' => $assignment->employee?->department?->name,
                    'editable' => false,
                    'can_delete' => false,
                ]);
            }
        }

        return $events;
    }

    /**
     * @param  array<string, mixed>  $filters
     * @return list<array<string, mixed>>
     */
    private function announcementEvents(User $user, array $filters, string $from, string $to): array
    {
        $query = Announcement::query()
            ->with('creator:id,name')
            ->where('status', 'published')
            ->whereNotNull('start_date')
            ->whereDate('start_date', '<=', $to)
            ->where(function (Builder $q) use ($from) {
                $q->whereDate('end_date', '>=', $from)
                    ->orWhere(function (Builder $inner) use ($from) {
                        $inner->whereNull('end_date')->whereDate('start_date', '>=', $from);
                    });
            })
            ->where(function (Builder $q) {
                $q->whereNull('published_at')->orWhere('published_at', '<=', now($this->timezone()));
            });

        $role = $user->roleName();
        if (! in_array($role, ['admin', 'hr'], true)) {
            $departmentId = $user->employee?->department_id;
            $query->where(function (Builder $q) use ($user, $role, $departmentId) {
                $q->where('audience_type', 'all')
                    ->orWhere(fn (Builder $inner) => $inner->where('audience_type', 'role')->where('audience_id', $role))
                    ->orWhere(fn (Builder $inner) => $inner->where('audience_type', 'user')->where('audience_id', (string) $user->id));

                if ($departmentId !== null) {
                    $q->orWhere(fn (Builder $inner) => $inner
                        ->where('audience_type', 'department')
                        ->where('audience_id', (string) $departmentId));
                }
            });
        }

        return $query->limit(500)->get()->map(function (Announcement $announcement) use ($user): array {
            $category = match ($announcement->category) {
                'holiday' => str_contains(mb_strtolower($announcement->title), 'special')
                    ? 'special_holiday'
                    : 'regular_holiday',
                'academic' => 'academic_activity',
                'event' => 'school_event',
                default => 'announcement',
            };

            return [
                'id' => 'announcement-'.$announcement->id,
                'source' => 'announcement',
                'category' => $category,
                'category_label' => $this->categoryLabel($category),
                'title' => $announcement->title,
                'description' => $announcement->message,
                'start_date' => $announcement->start_date->toDateString(),
                'end_date' => $announcement->end_date?->toDateString(),
                'start_time' => $allDay = $announcement->start_date->format('H:i') === '00:00' ? null : $announcement->start_date->format('H:i'),
                'end_time' => $announcement->end_date && $announcement->end_date->format('H:i') !== '00:00'
                    ? $announcement->end_date->format('H:i')
                    : null,
                'all_day' => $allDay === null,
                'location' => null,
                'organizer' => $announcement->creator?->name,
                'employee' => null,
                'department' => null,
                'department_id' => null,
                'status' => $announcement->status,
                'priority' => $announcement->priority,
                'related_task_id' => null,
                'link' => null,
                'editable' => false,
                'can_delete' => false,
                'detail' => [
                    'audience_type' => $announcement->audience_type,
                    'audience_id' => $announcement->audience_id,
                    'published_at' => $this->iso($announcement->published_at),
                    'created_by' => $announcement->creator?->name,
                ],
            ];
        })->values()->all();
    }

    /**
     * @param  array<string, mixed>  $filters
     * @return list<array<string, mixed>>
     */
    private function reportEvents(User $user, array $filters, string $from, string $to): array
    {
        $role = $user->roleName();
        $employee = $user->employee;

        $query = Report::query()
            ->with(['employee:id,first_name,middle_name,last_name,suffix,department_id', 'employee.department:id,name', 'task:id,title'])
            ->whereNotNull('deadline')
            ->whereDate('deadline', '>=', $from)
            ->whereDate('deadline', '<=', $to);

        if ($role === 'employee') {
            if (! $employee) {
                return [];
            }
            $query->where('employee_id', $employee->id);
        } elseif ($role === 'department_head') {
            $departmentId = $employee?->department_id;
            $query->whereHas('employee', fn (Builder $q) => $q->where('department_id', $departmentId));
        } elseif (! empty($filters['employee_id'])) {
            $query->where('employee_id', (int) $filters['employee_id']);
        }

        if (in_array($role, ['admin', 'hr'], true) && ! empty($filters['department_id'])) {
            $query->whereHas('employee', fn (Builder $q) => $q->where('department_id', (int) $filters['department_id']));
        }

        return $query->limit(500)->get()->map(fn (Report $report) => [
            'id' => 'report-'.$report->id,
            'source' => 'report',
            'category' => 'task_deadline',
            'category_label' => 'Report Deadline',
            'title' => $report->title,
            'description' => 'Report submission deadline for '.($report->task?->title ?? 'an assigned task'),
            'start_date' => $report->deadline->toDateString(),
            'end_date' => null,
            'start_time' => null,
            'end_time' => null,
            'all_day' => true,
            'location' => null,
            'organizer' => null,
            'employee' => $report->employee?->full_name,
            'department' => $report->employee?->department?->name,
            'department_id' => $report->employee?->department_id,
            'status' => $report->status?->value,
            'priority' => null,
            'related_task_id' => $report->task_id,
            'related_report_id' => $report->id,
            'link' => $this->reportLink($user, $report->id),
            'editable' => false,
            'can_delete' => false,
        ])->values()->all();
    }

    /**
     * @return array<string, mixed>
     */
    private function presentCalendarEvent(User $user, CalendarEvent $event): array
    {
        return [
            'id' => 'event-'.$event->id,
            'source' => 'event',
            'category' => $event->category,
            'category_label' => $this->categoryLabel($event->category),
            'title' => $event->title,
            'description' => $event->description,
            'start_date' => $event->start_date->toDateString(),
            'end_date' => $event->end_date?->toDateString(),
            'start_time' => $event->all_day ? null : $this->time($event->start_time),
            'end_time' => $event->all_day ? null : $this->time($event->end_time),
            'all_day' => (bool) $event->all_day,
            'location' => $event->location,
            'organizer' => $event->organizer ?? $event->creator?->name,
            'employee' => null,
            'department' => $event->department?->name,
            'department_id' => $event->department_id,
            'status' => $event->status,
            'priority' => null,
            'related_task_id' => null,
            'link' => null,
            'editable' => $this->canModify($user, $event),
            'can_delete' => $this->canModify($user, $event),
            'detail' => [
                'audience_type' => $event->audience_type,
                'audience_id' => $event->audience_id,
                'created_by' => $event->creator?->name,
            ],
        ];
    }

    private function matchesGroup(string $category, ?string $filter): bool
    {
        if ($filter === null || $filter === '' || $filter === 'all') {
            return true;
        }

        return match ($filter) {
            'school' => $category === 'school_event',
            'holidays' => in_array($category, ['regular_holiday', 'special_holiday'], true),
            'tasks' => in_array($category, ['task_start', 'task_deadline', 'task'], true),
            'meetings' => $category === 'meeting',
            'announcements' => $category === 'announcement',
            'academic' => $category === 'academic_activity',
            'hr' => $category === 'hr_activity',
            'department' => $category === 'department_activity',
            default => $category === $filter,
        };
    }

    /**
     * @param  array<string, mixed>  $event
     */
    private function matchesStatus(array $event, ?string $status): bool
    {
        return $status === null || $status === '' || ($event['status'] ?? null) === $status;
    }

    /**
     * @param  array<string, mixed>  $event
     */
    private function matchesPriority(array $event, ?string $priority): bool
    {
        return $priority === null || $priority === '' || ($event['priority'] ?? null) === $priority;
    }

    private function categoryLabel(string $category): string
    {
        return CalendarEvent::CATEGORIES[$category] ?? ucfirst(str_replace('_', ' ', $category));
    }

    /**
     * @return list<string>
     */
    private function manageableCategories(User $user): array
    {
        return match ($user->roleName()) {
            'admin' => array_keys(CalendarEvent::CATEGORIES),
            'hr' => self::HR_MANAGED,
            'department_head' => self::HEAD_MANAGED,
            default => [],
        };
    }

    private function canManageAny(User $user): bool
    {
        return $user->hasPermission('calendar.manage') && $this->manageableCategories($user) !== [];
    }

    private function assertCanManageCategory(User $user, string $category): void
    {
        if (! array_key_exists($category, CalendarEvent::CATEGORIES)) {
            throw new AuthorizationException('Unknown calendar category.');
        }

        if (! in_array($category, $this->manageableCategories($user), true)) {
            throw new AuthorizationException('You may not manage this calendar category.');
        }
    }

    private function canModify(User $user, CalendarEvent $event): bool
    {
        if ($user->roleName() === 'admin') {
            return true;
        }

        if (! $user->hasPermission('calendar.manage')) {
            return false;
        }

        if (! in_array($event->category, $this->manageableCategories($user), true)) {
            return false;
        }

        if ($user->roleName() === 'hr') {
            return true;
        }

        // Department heads may only modify their own department's events.
        return $event->created_by === $user->id
            && $event->department_id === $user->employee?->department_id;
    }

    private function assertCanModify(User $user, CalendarEvent $event): void
    {
        if (! $this->canModify($user, $event)) {
            throw new AuthorizationException('You may not modify this calendar event.');
        }
    }

    private function resolveDepartmentId(User $user, mixed $requested): ?int
    {
        return match ($user->roleName()) {
            'department_head' => $user->employee?->department_id,
            'admin', 'hr' => $requested !== null && $requested !== '' ? (int) $requested : null,
            default => null,
        };
    }

    private function resolveStatus(User $user, string $requested): string
    {
        if (! in_array($requested, CalendarEvent::STATUSES, true)) {
            return 'published';
        }

        // Only administrators may stage draft or cancelled institution events.
        return $user->roleName() === 'admin' ? $requested : 'published';
    }

    private function taskLink(User $user, ?int $taskId): ?string
    {
        if ($taskId === null) {
            return null;
        }

        return match ($user->roleName()) {
            'employee' => '/employee/tasks/'.$taskId,
            'department_head' => '/department-head/tasks/'.$taskId,
            default => '/tasks/'.$taskId,
        };
    }

    private function reportLink(User $user, int $reportId): ?string
    {
        return match ($user->roleName()) {
            'employee' => '/employee/reports/'.$reportId,
            'department_head' => '/department-head/reports/'.$reportId,
            default => '/admin/reports/'.$reportId,
        };
    }

    /** Authoritative school timezone for date boundaries and publish windows. */
    private function timezone(): string
    {
        return (string) config('jpc.timezone', config('app.timezone', 'UTC'));
    }

    private function iso(mixed $value): ?string
    {
        return $value ? Carbon::parse($value)->toIso8601String() : null;
    }

    private function time(mixed $value): ?string
    {
        return $value ? substr((string) $value, 0, 5) : null;
    }
}
