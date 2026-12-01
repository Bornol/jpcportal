<?php

namespace Tests\Feature\Api\Calendar;

use App\Models\Announcement;
use App\Models\CalendarEvent;
use App\Models\Department;
use App\Models\TaskAssignment;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\CreatesUsers;
use Tests\TestCase;

/**
 * Contract tests for the shared unified calendar API
 * (GET/POST/PUT/DELETE /api/v1/calendar).
 *
 * The same endpoint serves Admin, HR, Department Head and Employee, so these
 * tests assert both the merged DTO and the role scoping that keeps private
 * tasks and department data out of unauthorised calendars.
 */
class UnifiedCalendarApiTest extends TestCase
{
    use CreatesUsers;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed([RolePermissionSeeder::class]);
    }

    public function test_employee_sees_own_task_start_and_deadline_but_not_another_employees(): void
    {
        $department = Department::factory()->create();
        $employee = $this->employeeUser($department);
        $otherDepartment = Department::factory()->create();
        $otherEmployee = $this->employeeUser($otherDepartment);

        $from = now()->startOfMonth()->toDateString();
        $to = now()->endOfMonth()->toDateString();
        $start = now()->startOfMonth()->addDays(3)->toDateString();
        $due = now()->startOfMonth()->addDays(11)->toDateString();

        $own = TaskAssignment::factory()->create([
            'employee_id' => $employee->id,
            'start_date' => $start,
            'due_date' => $due,
            'status' => 'in_progress',
        ]);

        TaskAssignment::factory()->create([
            'employee_id' => $otherEmployee->id,
            'start_date' => $start,
            'due_date' => $due,
        ]);

        $this->loginAs($employee->user);

        $events = collect($this->getJson('/api/v1/calendar?from='.$from.'&to='.$to)->assertOk()->json('data.events'));

        $taskEvents = $events->filter(fn (array $event) => $event['source'] === 'task');

        $this->assertCount(2, $taskEvents);
        $this->assertTrue($taskEvents->contains(fn (array $event) => $event['id'] === 'task-'.$own->id.'-start' && $event['start_date'] === $start));
        $this->assertTrue($taskEvents->contains(fn (array $event) => $event['id'] === 'task-'.$own->id.'-deadline' && $event['start_date'] === $due));
        $this->assertFalse($taskEvents->contains(fn (array $event) => $event['employee'] !== $employee->full_name));
    }

    public function test_admin_created_school_event_is_visible_to_every_role_and_cannot_be_deleted_by_employee(): void
    {
        $admin = $this->adminUser();
        $date = now()->startOfMonth()->addDays(6)->toDateString();

        $this->loginAs($admin);
        $created = $this->postJson('/api/v1/calendar/events', [
            'title' => 'Foundation Day',
            'description' => 'Institution-wide celebration.',
            'category' => 'school_event',
            'start_date' => $date,
            'all_day' => true,
        ])->assertCreated()->json('data');

        $this->assertStringStartsWith('event-', $created['id']);

        $employee = $this->employeeUser(Department::factory()->create());
        $this->loginAs($employee->user);

        $events = collect($this->getJson('/api/v1/calendar?from='.$date.'&to='.$date)->assertOk()->json('data.events'));
        $this->assertTrue($events->contains(fn (array $event) => $event['id'] === $created['id']));
        $this->assertFalse($events->firstWhere('id', $created['id'])['editable']);

        $this->deleteJson('/api/v1/calendar/events/'.$this->eventId($created['id']))
            ->assertForbidden();

        $this->postJson('/api/v1/calendar/events', [
            'title' => 'Unauthorised event',
            'category' => 'school_event',
            'start_date' => $date,
        ])->assertForbidden();
    }

    public function test_hr_can_manage_hr_activity_but_not_school_events(): void
    {
        $hr = $this->hrUser();
        $date = now()->startOfMonth()->addDays(8)->toDateString();

        $this->loginAs($hr);

        $this->postJson('/api/v1/calendar/events', [
            'title' => 'HR Wellness Session',
            'category' => 'hr_activity',
            'start_date' => $date,
        ])->assertCreated();

        $this->postJson('/api/v1/calendar/events', [
            'title' => 'School-wide event',
            'category' => 'school_event',
            'start_date' => $date,
        ])->assertForbidden();
    }

    public function test_department_head_sees_only_own_department_tasks_and_events(): void
    {
        $own = Department::factory()->create();
        $other = Department::factory()->create();
        $head = $this->departmentHeadUser($own);
        $ownEmployee = $this->employeeUser($own);
        $otherEmployee = $this->employeeUser($other);

        $date = now()->startOfMonth()->addDays(4)->toDateString();

        $ownTask = TaskAssignment::factory()->create([
            'employee_id' => $ownEmployee->id,
            'start_date' => $date,
            'due_date' => $date,
        ]);

        TaskAssignment::factory()->create([
            'employee_id' => $otherEmployee->id,
            'start_date' => $date,
            'due_date' => $date,
        ]);

        $this->loginAs($head);

        $events = collect($this->getJson('/api/v1/calendar?from='.$date.'&to='.$date)->assertOk()->json('data.events'));
        $taskEvents = $events->filter(fn (array $event) => $event['source'] === 'task');

        $this->assertTrue($taskEvents->contains(fn (array $event) => $event['id'] === 'task-'.$ownTask->id.'-deadline'));
        $this->assertFalse($taskEvents->contains(fn (array $event) => $event['employee'] === $otherEmployee->full_name));

        // Department heads may schedule department activities, forced to their
        // own department, but never institution-wide protected categories.
        $created = $this->postJson('/api/v1/calendar/events', [
            'title' => 'Department planning meeting',
            'category' => 'department_activity',
            'start_date' => $date,
            'department_id' => $other->id,
        ])->assertCreated()->json('data');

        $this->assertSame($own->id, $created['department_id']);
        $this->assertTrue($created['editable']);

        $this->postJson('/api/v1/calendar/events', [
            'title' => 'Institution holiday',
            'category' => 'regular_holiday',
            'start_date' => $date,
        ])->assertForbidden();
    }

    public function test_published_holiday_announcement_reaches_employee_calendar_as_holiday(): void
    {
        $employee = $this->employeeUser(Department::factory()->create());
        $date = now()->startOfMonth()->addDays(15);

        $holiday = Announcement::create([
            'title' => 'Special Non-Working Holiday',
            'message' => 'Campus closed.',
            'category' => 'holiday',
            'audience_type' => 'all',
            'created_by' => $employee->user_id,
            'status' => 'published',
            'start_date' => $date->copy()->startOfDay(),
            'published_at' => now()->subDay(),
        ]);

        $this->loginAs($employee->user);

        $day = $date->toDateString();
        $events = collect($this->getJson('/api/v1/calendar?from='.$day.'&to='.$day)->assertOk()->json('data.events'));

        $event = $events->firstWhere('id', 'announcement-'.$holiday->id);

        $this->assertNotNull($event);
        $this->assertSame('special_holiday', $event['category']);
    }

    public function test_category_filter_returns_only_task_events(): void
    {
        $employee = $this->employeeUser(Department::factory()->create());
        $date = now()->startOfMonth()->addDays(5)->toDateString();

        TaskAssignment::factory()->create([
            'employee_id' => $employee->id,
            'start_date' => $date,
            'due_date' => $date,
        ]);

        CalendarEvent::create([
            'title' => 'Sports Day',
            'category' => 'school_event',
            'start_date' => $date,
            'status' => 'published',
        ]);

        $this->loginAs($employee->user);

        $events = collect($this->getJson('/api/v1/calendar?from='.$date.'&to='.$date.'&category=tasks')->assertOk()->json('data.events'));

        $this->assertNotEmpty($events);
        $this->assertTrue($events->every(fn (array $event) => in_array($event['category'], ['task', 'task_start', 'task_deadline'], true)));
    }

    public function test_calendar_uses_the_configured_school_timezone_for_its_default_window(): void
    {
        config(['jpc.timezone' => 'Asia/Manila']);

        $employee = $this->employeeUser(Department::factory()->create());
        $this->loginAs($employee->user);

        $meta = $this->getJson('/api/v1/calendar')->assertOk()->json('data.meta');

        $this->assertSame('Asia/Manila', $meta['timezone']);
        $this->assertSame(now('Asia/Manila')->startOfMonth()->toDateString(), $meta['from']);
        $this->assertSame(now('Asia/Manila')->endOfMonth()->toDateString(), $meta['to']);
    }

    private function eventId(string $prefixed): int
    {
        return (int) substr($prefixed, strlen('event-'));
    }
}
