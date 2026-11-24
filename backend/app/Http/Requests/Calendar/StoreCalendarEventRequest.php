<?php

namespace App\Http\Requests\Calendar;

use App\Models\CalendarEvent;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

/**
 * Validation for creating an institution-managed calendar event.
 *
 * Tasks, announcements and report deadlines are never created here — they stay
 * in their own tables and are merged by the unified calendar service.
 */
class StoreCalendarEventRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->hasPermission('calendar.manage') ?? false;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'title' => ['required', 'string', 'max:255'],
            'description' => ['nullable', 'string', 'max:5000'],
            'category' => ['required', 'string', Rule::in(array_keys(CalendarEvent::CATEGORIES))],
            'start_date' => ['required', 'date'],
            'end_date' => ['nullable', 'date', 'after_or_equal:start_date'],
            'start_time' => ['nullable', 'date_format:H:i'],
            'end_time' => ['nullable', 'date_format:H:i'],
            'all_day' => ['nullable', 'boolean'],
            'location' => ['nullable', 'string', 'max:255'],
            'organizer' => ['nullable', 'string', 'max:255'],
            'department_id' => ['nullable', 'integer', 'exists:departments,id'],
            'audience_type' => ['nullable', Rule::in(['all', 'role', 'department', 'user'])],
            'audience_id' => ['nullable', 'string', 'max:50'],
            'status' => ['nullable', Rule::in(CalendarEvent::STATUSES)],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'title.required' => 'Give the calendar event a title.',
            'category.required' => 'Choose an event category.',
            'category.in' => 'The selected category is not a valid calendar category.',
            'start_date.required' => 'Set the date this event starts.',
            'end_date.after_or_equal' => 'The end date cannot fall before the start date.',
            'start_time.date_format' => 'Times must use the 24-hour HH:MM format.',
            'end_time.date_format' => 'Times must use the 24-hour HH:MM format.',
        ];
    }

    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator): void {
            if ($this->boolean('all_day', true)) {
                return;
            }

            if (! $this->filled('start_time')) {
                $validator->errors()->add('start_time', 'Set a start time, or mark the event as all day.');
            }

            if ($this->filled('start_time') && $this->filled('end_time') && $this->input('end_time') < $this->input('start_time')) {
                $validator->errors()->add('end_time', 'The end time cannot fall before the start time.');
            }
        });
    }
}
