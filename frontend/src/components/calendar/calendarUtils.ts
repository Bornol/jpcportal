import type { CalendarEventItem } from '../../services/calendarService'

/** Local calendar helpers — never `toISOString()`, which shifts by UTC offset. */

export const WEEKDAYS = ['Sun', 'Mon', 'Tue', 'Wed', 'Thu', 'Fri', 'Sat']

export function isoDate(value: Date): string {
  const month = String(value.getMonth() + 1).padStart(2, '0')
  const day = String(value.getDate()).padStart(2, '0')
  return `${value.getFullYear()}-${month}-${day}`
}

export function parseLocalDate(value: string | null | undefined): Date | null {
  if (!value) return null
  const match = /^(\d{4})-(\d{2})-(\d{2})/.exec(value)
  if (!match) return null
  return new Date(Number(match[1]), Number(match[2]) - 1, Number(match[3]))
}

export function startOfMonth(date: Date): Date {
  return new Date(date.getFullYear(), date.getMonth(), 1)
}

export function endOfMonth(date: Date): Date {
  return new Date(date.getFullYear(), date.getMonth() + 1, 0)
}

/** Sunday-first weeks, matching the school calendar convention. */
export function startOfWeek(date: Date): Date {
  const day = new Date(date.getFullYear(), date.getMonth(), date.getDate())
  day.setDate(day.getDate() - day.getDay())
  return day
}

export function addDays(date: Date, days: number): Date {
  const next = new Date(date.getFullYear(), date.getMonth(), date.getDate())
  next.setDate(next.getDate() + days)
  return next
}

export function isSameDay(a: Date, b: Date): boolean {
  return (
    a.getFullYear() === b.getFullYear() &&
    a.getMonth() === b.getMonth() &&
    a.getDate() === b.getDate()
  )
}

/** Fixed six-row (42-cell) month grid aligned to Sunday. */
export function buildMonthCells(cursor: Date): Date[] {
  const gridStart = startOfWeek(startOfMonth(cursor))
  return Array.from({ length: 42 }, (_, index) => addDays(gridStart, index))
}

export function buildWeekCells(cursor: Date): Date[] {
  const start = startOfWeek(cursor)
  return Array.from({ length: 7 }, (_, index) => addDays(start, index))
}

export function monthTitle(cursor: Date): string {
  return cursor.toLocaleDateString('en-US', { month: 'long', year: 'numeric' })
}

export function weekTitle(cursor: Date): string {
  const start = startOfWeek(cursor)
  const end = addDays(start, 6)
  const startLabel = start.toLocaleDateString('en-US', { month: 'short', day: 'numeric' })
  const endLabel = end.toLocaleDateString('en-US', {
    month: 'short',
    day: 'numeric',
    year: 'numeric',
  })
  return `${startLabel} – ${endLabel}`
}

export function dayTitle(cursor: Date): string {
  return cursor.toLocaleDateString('en-US', {
    weekday: 'long',
    month: 'long',
    day: 'numeric',
    year: 'numeric',
  })
}

export function formatEventDate(value: string | null | undefined): string {
  const date = parseLocalDate(value)
  return date
    ? date.toLocaleDateString('en-US', {
        weekday: 'short',
        month: 'short',
        day: 'numeric',
        year: 'numeric',
      })
    : '—'
}

export function formatShortDate(value: string | null | undefined): string {
  const date = parseLocalDate(value)
  return date ? date.toLocaleDateString('en-US', { month: 'short', day: 'numeric' }) : '—'
}

export function formatTime(value: string | null | undefined): string | null {
  if (!value) return null
  const [hourString, minute] = value.split(':')
  const hour = Number(hourString)
  if (!Number.isFinite(hour)) return value
  const suffix = hour >= 12 ? 'PM' : 'AM'
  const displayHour = hour % 12 === 0 ? 12 : hour % 12
  return `${displayHour}:${minute ?? '00'} ${suffix}`
}

export function formatTimeRange(event: CalendarEventItem): string | null {
  if (event.all_day) return 'All day'
  const start = formatTime(event.start_time)
  const end = formatTime(event.end_time)
  if (start && end) return `${start} – ${end}`
  return start ?? end ?? null
}

export function humanise(value: string | null | undefined): string {
  if (!value) return '—'
  return value.replace(/[_-]+/g, ' ').replace(/\b\w/g, letter => letter.toUpperCase())
}

export function statusTone(status: string | null | undefined): string {
  switch (status) {
    case 'published':
    case 'active':
    case 'completed':
    case 'approved':
      return 'bg-emerald-100 text-emerald-800'
    case 'cancelled':
    case 'rejected':
      return 'bg-red-100 text-red-800'
    case 'draft':
      return 'bg-slate-100 text-slate-700'
    case 'in_progress':
    case 'submitted':
    case 'resubmitted':
    case 'under_review':
      return 'bg-blue-100 text-blue-800'
    case 'assigned':
    case 'accepted':
      return 'bg-amber-100 text-amber-800'
    case 'revision_required':
      return 'bg-orange-100 text-orange-800'
    default:
      return 'bg-slate-100 text-slate-700'
  }
}

export function priorityTone(priority: string | null | undefined): string {
  switch (priority) {
    case 'urgent':
      return 'bg-red-100 text-red-800'
    case 'high':
      return 'bg-orange-100 text-orange-800'
    case 'medium':
      return 'bg-amber-100 text-amber-800'
    case 'low':
      return 'bg-slate-100 text-slate-700'
    default:
      return 'bg-slate-100 text-slate-700'
  }
}

/** Inclusive range check so multi-day events show on every day they span. */
export function eventOccursOn(event: CalendarEventItem, day: string): boolean {
  const start = event.start_date
  const end = event.end_date ?? event.start_date
  return start <= day && day <= end
}

/**
 * Map every event onto each day it covers. A multi-day school event therefore
 * appears in every cell it actually spans rather than only its first day.
 */
export function groupEventsByDate(events: CalendarEventItem[]): Map<string, CalendarEventItem[]> {
  const map = new Map<string, CalendarEventItem[]>()

  for (const event of events) {
    const start = parseLocalDate(event.start_date)
    if (!start) continue
    const end = parseLocalDate(event.end_date ?? event.start_date) ?? start
    let cursor = start
    let guard = 0

    while (cursor <= end && guard < 366) {
      const key = isoDate(cursor)
      const list = map.get(key)
      if (list) list.push(event)
      else map.set(key, [event])
      cursor = addDays(cursor, 1)
      guard += 1
    }
  }

  for (const list of map.values()) {
    list.sort((a, b) => {
      const timeA = a.start_time ?? '00:00'
      const timeB = b.start_time ?? '00:00'
      return timeA.localeCompare(timeB) || a.title.localeCompare(b.title)
    })
  }

  return map
}

/** API window for the current view, always a full visible span. */
export function rangeForView(view: 'month' | 'week' | 'day' | 'agenda', cursor: Date): { from: string; to: string } {
  if (view === 'week') {
    const start = startOfWeek(cursor)
    return { from: isoDate(start), to: isoDate(addDays(start, 6)) }
  }
  if (view === 'day') {
    return { from: isoDate(cursor), to: isoDate(cursor) }
  }
  if (view === 'agenda') {
    return { from: isoDate(startOfMonth(cursor)), to: isoDate(endOfMonth(cursor)) }
  }
  return { from: isoDate(startOfWeek(startOfMonth(cursor))), to: isoDate(addDays(startOfWeek(startOfMonth(cursor)), 41)) }
}

export function stepCursor(view: 'month' | 'week' | 'day' | 'agenda', cursor: Date, direction: -1 | 1): Date {
  if (view === 'month' || view === 'agenda') {
    return new Date(cursor.getFullYear(), cursor.getMonth() + direction, 1)
  }
  if (view === 'week') {
    return addDays(cursor, 7 * direction)
  }
  return addDays(cursor, direction)
}

export function relativeLabel(value: string, today: Date): string | null {
  const date = parseLocalDate(value)
  if (!date) return null
  const start = new Date(today.getFullYear(), today.getMonth(), today.getDate())
  const days = Math.round((date.getTime() - start.getTime()) / 86_400_000)
  if (days === 0) return 'Today'
  if (days === 1) return 'Tomorrow'
  if (days === -1) return 'Yesterday'
  if (days < 0) return `${Math.abs(days)}d ago`
  if (days <= 7) return `In ${days} days`
  return null
}
