import { apiRequest } from './api'

/**
 * Unified School Calendar API client.
 *
 * One endpoint — `GET /api/v1/calendar` — serves Admin, HR, Department Head and
 * Employee. The backend already scopes every event to the signed-in user, so
 * the client never filters for security; filters here are presentation only.
 */

export type CalendarSource = 'event' | 'task' | 'announcement' | 'report'

export interface CalendarEventDetail {
  audience_type?: string | null
  audience_id?: string | null
  published_at?: string | null
  created_by?: string | null
}

export interface CalendarEventItem {
  id: string
  source: CalendarSource | string
  category: string
  category_label: string
  title: string
  description: string | null
  start_date: string
  end_date: string | null
  start_time: string | null
  end_time: string | null
  all_day: boolean
  location: string | null
  organizer: string | null
  employee: string | null
  department: string | null
  department_id: number | null
  status: string | null
  priority: string | null
  /** Real task progress from the assignment record; never invented client-side. */
  progress?: number | null
  submission_status?: string | null
  completed_at?: string | null
  task_start_date?: string | null
  task_due_date?: string | null
  assignment_start_date?: string | null
  assignment_due_date?: string | null
  task_status?: string | null
  attachments?: Array<{ name: string; url: string }>
  related_task_id?: number | null
  related_report_id?: number | null
  link: string | null
  editable: boolean
  can_delete: boolean
  detail?: CalendarEventDetail
}

export interface CalendarFilterOption {
  id: number
  name: string
}

export interface CalendarEmployeeOption {
  id: number
  name: string
  employee_number: string | null
  department_id: number | null
  department: string | null
}

export interface CalendarFilterOptions {
  groups: Record<string, string>
  categories: Record<string, string>
  departments: CalendarFilterOption[]
  employees: CalendarEmployeeOption[]
  statuses: string[]
  priorities: string[]
  can_manage: boolean
  manageable_categories: string[]
}

export interface CalendarMeta {
  from: string
  to: string
  count: number
  timezone: string
}

export interface CalendarData {
  events: CalendarEventItem[]
  meta: CalendarMeta
  filters: CalendarFilterOptions
}

export interface CalendarFilters {
  from?: string
  to?: string
  category?: string
  status?: string
  priority?: string
  department_id?: number | string
  employee_id?: number | string
}

export interface CalendarEventPayload {
  title: string
  description?: string | null
  category: string
  start_date: string
  end_date?: string | null
  start_time?: string | null
  end_time?: string | null
  all_day?: boolean
  location?: string | null
  organizer?: string | null
  department_id?: number | string | null
  audience_type?: string | null
  audience_id?: string | null
  status?: string | null
}

function toQueryString(params: Record<string, unknown>): string {
  const search = new URLSearchParams()
  for (const [key, value] of Object.entries(params)) {
    if (value !== undefined && value !== null && value !== '') {
      search.append(key, String(value))
    }
  }
  const query = search.toString()
  return query ? `?${query}` : ''
}

export function getCalendar(filters: CalendarFilters): Promise<{ data: CalendarData }> {
  return apiRequest<CalendarData>(`/calendar${toQueryString({ ...filters })}`)
}

export function createCalendarEvent(
  payload: CalendarEventPayload,
): Promise<{ data: CalendarEventItem }> {
  return apiRequest<CalendarEventItem>('/calendar/events', { method: 'POST', body: payload })
}

export function updateCalendarEvent(
  id: number | string,
  payload: Partial<CalendarEventPayload>,
): Promise<{ data: CalendarEventItem }> {
  return apiRequest<CalendarEventItem>(`/calendar/events/${id}`, { method: 'PUT', body: payload })
}

export function deleteCalendarEvent(id: number | string): Promise<{ data: unknown }> {
  return apiRequest<unknown>(`/calendar/events/${id}`, { method: 'DELETE' })
}

/** Strips the source prefix (`event-12` → `12`) for institution event writes. */
export function institutionEventId(id: string): number | null {
  if (!id.startsWith('event-')) return null
  const parsed = Number(id.slice('event-'.length))
  return Number.isFinite(parsed) ? parsed : null
}
