<?php

namespace App\Http\Controllers\Api\V1\Calendar;

use App\Http\Controllers\Controller;
use App\Http\Requests\Calendar\StoreCalendarEventRequest;
use App\Http\Requests\Calendar\UpdateCalendarEventRequest;
use App\Models\CalendarEvent;
use App\Services\Calendar\UnifiedCalendarService;
use App\Support\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * One calendar API shared by Admin, HR, Department Head and Employee.
 *
 * Authorization is enforced here and in the service (not in the React client):
 * every role sees only the institution events, tasks, announcements and report
 * deadlines it is entitled to, and only authorised managers may write.
 */
class CalendarController extends Controller
{
    public function __construct(
        private readonly UnifiedCalendarService $calendar,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $filters = $request->validate([
            'from' => ['nullable', 'date'],
            'to' => ['nullable', 'date'],
            'category' => ['nullable', 'string', 'max:40'],
            'status' => ['nullable', 'string', 'max:40'],
            'priority' => ['nullable', 'string', 'max:20'],
            'department_id' => ['nullable', 'integer', 'exists:departments,id'],
            'employee_id' => ['nullable', 'integer', 'exists:employees,id'],
        ]);

        return ApiResponse::success(
            'Unified school calendar loaded successfully.',
            $this->calendar->events($request->user(), $filters),
        );
    }

    public function store(StoreCalendarEventRequest $request): JsonResponse
    {
        $event = $this->calendar->create($request->user(), $request->validated());

        return ApiResponse::created(
            'Calendar event created successfully.',
            $this->calendar->present($request->user(), $event),
        );
    }

    public function show(Request $request, CalendarEvent $calendarEvent): JsonResponse
    {
        $this->authorize('view', $calendarEvent);

        // Enforce the same audience/department scoping used by the list so a
        // guessed event id cannot leak another department's calendar record.
        $visible = CalendarEvent::query()
            ->visibleTo($request->user())
            ->findOrFail($calendarEvent->id);

        return ApiResponse::success(
            'Calendar event loaded successfully.',
            $this->calendar->present($request->user(), $visible),
        );
    }

    public function update(UpdateCalendarEventRequest $request, CalendarEvent $calendarEvent): JsonResponse
    {
        $this->authorize('update', $calendarEvent);

        $event = $this->calendar->update($request->user(), $calendarEvent, $request->validated());

        return ApiResponse::success(
            'Calendar event updated successfully.',
            $this->calendar->present($request->user(), $event),
        );
    }

    public function destroy(Request $request, CalendarEvent $calendarEvent): JsonResponse
    {
        $this->authorize('delete', $calendarEvent);

        $this->calendar->delete($request->user(), $calendarEvent);

        return ApiResponse::success('Calendar event deleted successfully.');
    }
}
