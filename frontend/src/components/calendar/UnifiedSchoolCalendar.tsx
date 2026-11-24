import { useCallback, useEffect, useMemo, useState } from 'react'
import { useAuth } from '../../auth/useAuth'
import { getApiErrorMessage } from '../../utils/apiError'
import { deleteCalendarEvent, getCalendar, institutionEventId } from '../../services/calendarService'
import type {
  CalendarEventItem,
  CalendarFilterOptions,
} from '../../services/calendarService'
import { CalendarHeader } from './CalendarHeader'
import { CalendarToolbar } from './CalendarToolbar'
import { CalendarFilters } from './CalendarFilters'
import type { CalendarFilterState } from './CalendarFilters'
import { CalendarLegend } from './CalendarLegend'
import { CalendarAgendaView, CalendarDayView, CalendarMonthView, CalendarWeekView } from './CalendarViews'
import { CalendarEventDetails } from './CalendarEventDetails'
import { CalendarEventModal } from './CalendarEventModal'
import { groupForCategory, matchesGroup } from './calendarConfig'
import type { CalendarGroupKey } from './calendarConfig'
import {
  dayTitle,
  groupEventsByDate,
  isoDate,
  monthTitle,
  rangeForView,
  stepCursor,
  weekTitle,
} from './calendarUtils'

export type CalendarViewMode = 'month' | 'week' | 'day' | 'agenda'

const ROLE_LABELS: Record<string, string> = {
  admin: 'Admin',
  hr: 'HR',
  department_head: 'Department Head',
  employee: 'Employee',
}

const EMPTY_OPTIONS: CalendarFilterOptions = {
  groups: {},
  categories: {},
  departments: [],
  employees: [],
  statuses: [],
  priorities: [],
  can_manage: false,
  manageable_categories: [],
}

const initialFilters: CalendarFilterState = {
  group: 'all',
  search: '',
  departmentId: '',
  employeeId: '',
  status: '',
  priority: '',
  from: '',
  to: '',
}

/**
 * ONE Unified School Calendar shared by Admin, HR, Department Head and Employee.
 *
 * Every role renders this component. The backend enforces visibility; this
 * component only applies presentation filters on the records it is given.
 */
export function UnifiedSchoolCalendar({ subtitle }: { subtitle?: string }) {
  const { user } = useAuth()
  const role = user?.role ?? 'employee'
  const today = useMemo(() => new Date(), [])

  const [view, setView] = useState<CalendarViewMode>('month')
  const [cursor, setCursor] = useState<Date>(() => new Date())
  const [filters, setFilters] = useState<CalendarFilterState>(initialFilters)

  const [events, setEvents] = useState<CalendarEventItem[]>([])
  const [options, setOptions] = useState<CalendarFilterOptions>(EMPTY_OPTIONS)
  const [loading, setLoading] = useState(true)
  const [error, setError] = useState<string | null>(null)

  const [selected, setSelected] = useState<CalendarEventItem | null>(null)
  const [modalEvent, setModalEvent] = useState<CalendarEventItem | null>(null)
  const [creating, setCreating] = useState(false)
  const [deletingId, setDeletingId] = useState<string | null>(null)

  const range = useMemo(() => {
    if (filters.from && filters.to) return { from: filters.from, to: filters.to }
    if (filters.from) return { from: filters.from, to: filters.from }
    if (filters.to) return { from: filters.to, to: filters.to }
    return rangeForView(view, cursor)
  }, [filters.from, filters.to, view, cursor])

  const load = useCallback(async () => {
    setLoading(true)
    setError(null)
    try {
      const response = await getCalendar({
        from: range.from,
        to: range.to,
        department_id: filters.departmentId || undefined,
        employee_id: filters.employeeId || undefined,
        status: filters.status || undefined,
        priority: filters.priority || undefined,
      })
      setEvents(Array.isArray(response.data?.events) ? response.data.events : [])
      if (response.data?.filters) setOptions(response.data.filters)
    } catch (cause) {
      setEvents([])
      setError(getApiErrorMessage(cause, 'Unable to load the calendar. Please try again.'))
    } finally {
      setLoading(false)
    }
  }, [range.from, range.to, filters.departmentId, filters.employeeId, filters.status, filters.priority])

  useEffect(() => {
    void load()
  }, [load])

  const refresh = () => {
    void load()
  }

  // Auto-reflect database changes when the user returns to the tab, and
  // periodically while it stays open.
  useEffect(() => {
    const onRefresh = () => {
      if (document.visibilityState === 'visible') void load()
    }
    window.addEventListener('focus', onRefresh)
    document.addEventListener('visibilitychange', onRefresh)
    const timer = window.setInterval(onRefresh, 120_000)
    return () => {
      window.removeEventListener('focus', onRefresh)
      document.removeEventListener('visibilitychange', onRefresh)
      window.clearInterval(timer)
    }
  }, [load])

  const patchFilters = (patch: Partial<CalendarFilterState>) => {
    setFilters(previous => ({ ...previous, ...patch }))
  }

  const filteredEvents = useMemo(() => {
    const search = filters.search.trim().toLowerCase()
    return events.filter(event => {
      if (!matchesGroup(event, filters.group)) return false
      if (!search) return true
      const haystack = [
        event.title,
        event.description,
        event.employee,
        event.department,
        event.category_label,
        event.location,
        event.organizer,
      ].filter(Boolean).join(' ').toLowerCase()
      return haystack.includes(search)
    })
  }, [events, filters.group, filters.search])

  const counts = useMemo(() => {
    const next: Record<string, number> = { all: events.length }
    for (const event of events) {
      const group = groupForCategory(event.category) as CalendarGroupKey
      next[group] = (next[group] ?? 0) + 1
    }
    return next
  }, [events])

  const eventsByDate = useMemo(() => groupEventsByDate(filteredEvents), [filteredEvents])

  const title = useMemo(() => {
    if (view === 'month' || view === 'agenda') return monthTitle(cursor)
    if (view === 'week') return weekTitle(cursor)
    return dayTitle(cursor)
  }, [view, cursor])

  const changeView = (next: CalendarViewMode) => {
    setView(next)
  }

  const previous = () => setCursor(current => stepCursor(view, current, -1))
  const next = () => setCursor(current => stepCursor(view, current, 1))
  const goToday = () => setCursor(new Date())

  const openDay = (day: Date) => {
    setCursor(day)
    setView('day')
  }

  const saved = () => {
    setModalEvent(null)
    setCreating(false)
    void load()
  }

  const handleDelete = async (event: CalendarEventItem) => {
    const id = institutionEventId(event.id)
    if (id === null) return
    if (!window.confirm(`Delete “${event.title}”? This cannot be undone.`)) return

    setDeletingId(event.id)
    try {
      await deleteCalendarEvent(id)
      setSelected(null)
      void load()
    } catch (cause) {
      setError(getApiErrorMessage(cause, 'Unable to delete this event.'))
    } finally {
      setDeletingId(null)
    }
  }

  return (
    <div className="mx-auto max-w-content space-y-4 p-4 sm:p-6">
      <CalendarHeader
        roleLabel={ROLE_LABELS[role] ?? undefined}
        subtitle={subtitle}
        canManage={options.can_manage}
        creating={creating || !!modalEvent}
        onRefresh={refresh}
        onCreate={() => setCreating(true)}
      />

      <CalendarLegend />

      <CalendarToolbar
        view={view}
        title={title}
        loading={loading}
        onViewChange={changeView}
        onPrevious={previous}
        onToday={goToday}
        onNext={next}
      />

      <CalendarFilters
        filters={filters}
        onChange={patchFilters}
        counts={counts}
        departments={options.departments}
        employees={options.employees}
        statuses={options.statuses}
        priorities={options.priorities}
        canFilterDepartment={options.departments.length > 1}
      />

      {error ? (
        <div role="alert" className="flex flex-wrap items-center justify-between gap-2 rounded-xl border border-red-200 bg-red-50 p-4 text-sm text-red-700">
          <span>{error}</span>
          <button
            type="button"
            onClick={refresh}
            className="rounded-lg border border-red-300 px-3 py-1.5 text-xs font-bold hover:bg-red-100"
          >
            Retry
          </button>
        </div>
      ) : null}

      {loading && events.length === 0 ? (
        <div className="rounded-2xl border border-line bg-white p-10 text-center shadow-jpc">
          <div className="mx-auto h-8 w-8 animate-spin rounded-full border-4 border-jpc-600 border-t-transparent" />
          <p className="mt-3 text-sm text-slate-500">Loading calendar…</p>
        </div>
      ) : view === 'month' ? (
        <CalendarMonthView
          cursor={cursor}
          today={today}
          eventsByDate={eventsByDate}
          onSelectEvent={setSelected}
          onOpenDay={openDay}
        />
      ) : view === 'week' ? (
        <CalendarWeekView
          cursor={cursor}
          today={today}
          eventsByDate={eventsByDate}
          onSelectEvent={setSelected}
        />
      ) : view === 'day' ? (
        <CalendarDayView
          cursor={cursor}
          today={today}
          events={filteredEvents.filter(event => {
            const day = isoDate(cursor)
            return event.start_date <= day && day <= (event.end_date ?? event.start_date)
          })}
          onSelectEvent={setSelected}
        />
      ) : (
        <CalendarAgendaView events={filteredEvents} onSelectEvent={setSelected} />
      )}

      {selected ? (
        <CalendarEventDetails
          event={selected}
          canManage={options.can_manage}
          deleting={deletingId === selected.id}
          onClose={() => setSelected(null)}
          onEdit={event => {
            setSelected(null)
            setModalEvent(event)
          }}
          onDelete={handleDelete}
        />
      ) : null}

      {creating || modalEvent ? (
        <CalendarEventModal
          key={modalEvent?.id ?? 'new'}
          event={modalEvent}
          options={options}
          onClose={() => {
            setCreating(false)
            setModalEvent(null)
          }}
          onSaved={saved}
        />
      ) : null}
    </div>
  )
}
