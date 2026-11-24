import { useState } from 'react'
import { X } from 'lucide-react'
import {
  createCalendarEvent,
  institutionEventId,
  updateCalendarEvent,
} from '../../services/calendarService'
import type {
  CalendarEventItem,
  CalendarEventPayload,
  CalendarFilterOptions,
} from '../../services/calendarService'
import { creatableCategories } from './calendarConfig'
import { getApiErrorMessage } from '../../utils/apiError'

/**
 * Shared create/edit modal for institution-managed events. Category choices
 * come from the backend (`manageable_categories`), so a role can never submit a
 * category it is not allowed to manage. The API enforces the same rule again.
 */
export function CalendarEventModal({
  event,
  options,
  onClose,
  onSaved,
}: {
  event: CalendarEventItem | null
  options: CalendarFilterOptions
  onClose: () => void
  onSaved: (event: CalendarEventItem) => void
}) {
  const categories = creatableCategories(options.manageable_categories)
  const canSetStatus = options.manageable_categories.includes('school_event')
  const canChooseDepartment = options.departments.length > 1

  const [title, setTitle] = useState(event?.title ?? '')
  const [description, setDescription] = useState(event?.description ?? '')
  const [category, setCategory] = useState(event?.category ?? categories[0]?.key ?? 'department_activity')
  const [startDate, setStartDate] = useState(event?.start_date ?? '')
  const [endDate, setEndDate] = useState(event?.end_date ?? '')
  const [allDay, setAllDay] = useState(event?.all_day ?? true)
  const [startTime, setStartTime] = useState(event?.start_time ?? '')
  const [endTime, setEndTime] = useState(event?.end_time ?? '')
  const [location, setLocation] = useState(event?.location ?? '')
  const [organizer, setOrganizer] = useState(event?.organizer ?? '')
  const [departmentId, setDepartmentId] = useState(
    event?.department_id ? String(event.department_id) : '',
  )
  const [audienceType, setAudienceType] = useState(event?.detail?.audience_type ?? 'all')
  const [audienceId, setAudienceId] = useState(event?.detail?.audience_id ?? '')
  const [status, setStatus] = useState(event?.status ?? 'published')
  const [saving, setSaving] = useState(false)
  const [error, setError] = useState<string | null>(null)

  const submit = async (formEvent: React.FormEvent) => {
    formEvent.preventDefault()
    setError(null)

    if (!title.trim()) {
      setError('Give the event a title.')
      return
    }
    if (!startDate) {
      setError('Choose the event start date.')
      return
    }

    const payload: CalendarEventPayload = {
      title: title.trim(),
      description: description.trim() || null,
      category,
      start_date: startDate,
      end_date: endDate || null,
      all_day: allDay,
      start_time: allDay ? null : startTime || null,
      end_time: allDay ? null : endTime || null,
      location: location.trim() || null,
      organizer: organizer.trim() || null,
      department_id: canChooseDepartment && departmentId ? departmentId : undefined,
      audience_type: audienceType,
      audience_id: audienceType === 'all' ? null : audienceId || null,
      ...(canSetStatus ? { status } : {}),
    }

    setSaving(true)
    try {
      const id = event ? institutionEventId(event.id) : null
      const response = event && id !== null
        ? await updateCalendarEvent(id, payload)
        : await createCalendarEvent(payload)
      onSaved(response.data)
    } catch (cause) {
      setError(getApiErrorMessage(cause, 'Unable to save this calendar event.'))
    } finally {
      setSaving(false)
    }
  }

  const fieldClass =
    'w-full rounded-xl border border-line bg-white px-3 py-2 text-sm text-slate-800 focus:border-jpc-500 focus:outline-none focus:ring-2 focus:ring-jpc-100'

  return (
    <div
      role="dialog"
      aria-modal="true"
      aria-label={event ? 'Edit calendar event' : 'New calendar event'}
      onClick={onClose}
      className="fixed inset-0 z-50 flex items-end justify-center bg-slate-900/50 backdrop-blur-sm sm:items-center sm:p-4"
    >
      <form
        onSubmit={submit}
        onClick={clickEvent => clickEvent.stopPropagation()}
        className="max-h-[92vh] w-full overflow-y-auto rounded-t-2xl bg-white p-5 shadow-2xl sm:max-w-2xl sm:rounded-2xl"
      >
        <div className="flex items-start justify-between gap-3">
          <div>
            <h2 className="text-lg font-bold text-slate-900">
              {event ? 'Edit calendar event' : 'New calendar event'}
            </h2>
            <p className="text-xs text-slate-500">
              Tasks, announcements and report deadlines stay in their own modules and appear here automatically.
            </p>
          </div>
          <button
            type="button"
            onClick={onClose}
            aria-label="Close"
            className="grid h-8 w-8 place-items-center rounded-lg text-slate-400 hover:bg-slate-100 hover:text-slate-700"
          >
            <X size={16} />
          </button>
        </div>

        {error ? (
          <p role="alert" className="mt-3 rounded-xl border border-red-200 bg-red-50 p-3 text-sm text-red-700">
            {error}
          </p>
        ) : null}

        <div className="mt-4 grid gap-3 sm:grid-cols-2">
          <label className="sm:col-span-2">
            <span className="mb-1 block text-xs font-semibold text-slate-600">Title</span>
            <input value={title} onChange={e => setTitle(e.target.value)} className={fieldClass} required />
          </label>

          <label>
            <span className="mb-1 block text-xs font-semibold text-slate-600">Category</span>
            <select
              value={category}
              onChange={e => setCategory(e.target.value)}
              className={fieldClass}
              disabled={categories.length === 0}
            >
              {categories.map(option => (
                <option key={option.key} value={option.key}>{option.label}</option>
              ))}
            </select>
          </label>

          {canSetStatus ? (
            <label>
              <span className="mb-1 block text-xs font-semibold text-slate-600">Status</span>
              <select value={status} onChange={e => setStatus(e.target.value)} className={fieldClass}>
                <option value="published">Published</option>
                <option value="draft">Draft</option>
                <option value="cancelled">Cancelled</option>
              </select>
            </label>
          ) : null}

          <label className="sm:col-span-2">
            <span className="mb-1 block text-xs font-semibold text-slate-600">Description</span>
            <textarea
              value={description}
              onChange={e => setDescription(e.target.value)}
              rows={3}
              className={fieldClass}
            />
          </label>

          <label>
            <span className="mb-1 block text-xs font-semibold text-slate-600">Start date</span>
            <input type="date" value={startDate} onChange={e => setStartDate(e.target.value)} className={fieldClass} required />
          </label>
          <label>
            <span className="mb-1 block text-xs font-semibold text-slate-600">End date (optional)</span>
            <input type="date" value={endDate} onChange={e => setEndDate(e.target.value)} className={fieldClass} />
          </label>

          <label className="flex items-center gap-2 text-sm font-medium text-slate-700">
            <input type="checkbox" checked={allDay} onChange={e => setAllDay(e.target.checked)} />
            All day event
          </label>

          {!allDay ? (
            <>
              <label>
                <span className="mb-1 block text-xs font-semibold text-slate-600">Start time</span>
                <input type="time" value={startTime} onChange={e => setStartTime(e.target.value)} className={fieldClass} />
              </label>
              <label>
                <span className="mb-1 block text-xs font-semibold text-slate-600">End time</span>
                <input type="time" value={endTime} onChange={e => setEndTime(e.target.value)} className={fieldClass} />
              </label>
            </>
          ) : null}

          <label>
            <span className="mb-1 block text-xs font-semibold text-slate-600">Location</span>
            <input value={location} onChange={e => setLocation(e.target.value)} className={fieldClass} />
          </label>
          <label>
            <span className="mb-1 block text-xs font-semibold text-slate-600">Organizer</span>
            <input value={organizer} onChange={e => setOrganizer(e.target.value)} className={fieldClass} />
          </label>

          {canChooseDepartment ? (
            <label>
              <span className="mb-1 block text-xs font-semibold text-slate-600">Department</span>
              <select value={departmentId} onChange={e => setDepartmentId(e.target.value)} className={fieldClass}>
                <option value="">School-wide</option>
                {options.departments.map(department => (
                  <option key={department.id} value={department.id}>{department.name}</option>
                ))}
              </select>
            </label>
          ) : null}

          <label>
            <span className="mb-1 block text-xs font-semibold text-slate-600">Audience</span>
            <select value={audienceType} onChange={e => setAudienceType(e.target.value)} className={fieldClass}>
              <option value="all">Everyone</option>
              {options.can_manage && options.departments.length > 0 ? <option value="department">Department</option> : null}
              <option value="role">Role</option>
              <option value="user">Specific person</option>
            </select>
          </label>

          {audienceType !== 'all' ? (
            <label>
              <span className="mb-1 block text-xs font-semibold text-slate-600">
                {audienceType === 'department' ? 'Department ID' : audienceType === 'role' ? 'Role' : 'User ID'}
              </span>
              {audienceType === 'department' ? (
                <select value={audienceId} onChange={e => setAudienceId(e.target.value)} className={fieldClass}>
                  <option value="">Select department</option>
                  {options.departments.map(department => (
                    <option key={department.id} value={department.id}>{department.name}</option>
                  ))}
                </select>
              ) : audienceType === 'role' ? (
                <select value={audienceId} onChange={e => setAudienceId(e.target.value)} className={fieldClass}>
                  <option value="">Select role</option>
                  {['admin', 'hr', 'department_head', 'employee'].map(role => (
                    <option key={role} value={role}>{role.replace('_', ' ')}</option>
                  ))}
                </select>
              ) : (
                <select value={audienceId} onChange={e => setAudienceId(e.target.value)} className={fieldClass}>
                  <option value="">Select person</option>
                  {options.employees.map(employee => (
                    <option key={employee.id} value={employee.id}>{employee.name}</option>
                  ))}
                </select>
              )}
            </label>
          ) : null}
        </div>

        <div className="mt-5 flex flex-col-reverse gap-2 sm:flex-row sm:justify-end">
          <button
            type="button"
            onClick={onClose}
            className="rounded-xl bg-slate-100 px-4 py-2.5 text-sm font-semibold text-slate-700 hover:bg-slate-200"
          >
            Cancel
          </button>
          <button
            type="submit"
            disabled={saving || categories.length === 0}
            className="rounded-xl bg-jpc-600 px-5 py-2.5 text-sm font-semibold text-white hover:bg-jpc-700 disabled:opacity-60"
          >
            {saving ? 'Saving…' : event ? 'Save changes' : 'Create event'}
          </button>
        </div>
      </form>
    </div>
  )
}
