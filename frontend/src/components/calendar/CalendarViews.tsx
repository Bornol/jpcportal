import type { CalendarEventItem } from '../../services/calendarService'
import { styleForCategory } from './calendarConfig'
import {
  buildMonthCells,
  formatEventDate,
  formatTimeRange,
  isSameDay,
  isoDate,
  WEEKDAYS,
} from './calendarUtils'

/** Shared month grid. Identical for every role. */
export function CalendarMonthView({
  cursor,
  today,
  eventsByDate,
  onSelectEvent,
  onOpenDay,
}: {
  cursor: Date
  today: Date
  eventsByDate: Map<string, CalendarEventItem[]>
  onSelectEvent: (event: CalendarEventItem) => void
  onOpenDay: (day: Date) => void
}) {
  const cells = buildMonthCells(cursor)

  return (
    <div className="overflow-hidden rounded-2xl border border-line bg-white shadow-jpc">
      <div className="grid grid-cols-7 border-b border-line bg-mint-100 text-center text-[11px] font-bold uppercase tracking-wider text-jpc-700">
        {WEEKDAYS.map(day => (
          <div key={day} className="py-2.5">{day}</div>
        ))}
      </div>

      <div className="grid grid-cols-7">
        {cells.map(cell => {
          const inMonth = cell.getMonth() === cursor.getMonth() && cell.getFullYear() === cursor.getFullYear()
          const isToday = isSameDay(cell, today)
          const dayEvents = eventsByDate.get(isoDate(cell)) ?? []
          const dateLabel = cell.toLocaleDateString('en-US', {
            weekday: 'long',
            year: 'numeric',
            month: 'long',
            day: 'numeric',
          })

          return (
            <div
              key={isoDate(cell)}
              className={`relative flex min-h-[104px] flex-col gap-1 border-b border-r border-line p-1.5 text-left transition-colors sm:min-h-[124px] [&:nth-child(7n)]:border-r-0 [&:nth-last-child(-n+7)]:border-b-0 ${
                inMonth ? 'bg-white' : 'bg-mint-50'
              }`}
            >
              <div className="flex items-center justify-between">
                <button
                  type="button"
                  onClick={() => onOpenDay(cell)}
                  aria-label={dayEvents.length > 0
                    ? `${dateLabel}, ${dayEvents.length} event${dayEvents.length === 1 ? '' : 's'}`
                    : dateLabel}
                  className={`grid h-6 w-6 place-items-center rounded-full text-xs font-semibold tabular-nums transition-colors hover:bg-mint-200 ${
                    isToday ? 'bg-jpc-600 text-white' : inMonth ? 'text-slate-700' : 'text-slate-400'
                  }`}
                >
                  {cell.getDate()}
                </button>
                {isToday ? <span className="text-[9px] font-bold uppercase text-jpc-600">Today</span> : null}
              </div>

              {dayEvents.length > 0 ? (
                <div className="flex w-full min-w-0 flex-col gap-0.5">
                  {dayEvents.slice(0, 3).map(event => {
                    const style = styleForCategory(event.category)
                    return (
                      <button
                        key={`${event.id}-${isoDate(cell)}`}
                        type="button"
                        onClick={() => onSelectEvent(event)}
                        title={`${style.label}: ${event.title}`}
                        className={`flex w-full min-w-0 items-center gap-1 rounded px-1 py-0.5 text-left text-[10px] font-semibold leading-tight ${style.chip}`}
                      >
                        <span className={`h-1.5 w-1.5 shrink-0 rounded-full ${style.dot}`} aria-hidden />
                        <span className="truncate">{event.title}</span>
                      </button>
                    )
                  })}
                  {dayEvents.length > 3 ? (
                    <button
                      type="button"
                      onClick={() => onOpenDay(cell)}
                      className="w-full rounded px-1 py-0.5 text-left text-[10px] font-semibold text-slate-500 hover:bg-mint-200 hover:text-jpc-700"
                    >
                      +{dayEvents.length - 3} more
                    </button>
                  ) : null}
                </div>
              ) : null}
            </div>
          )
        })}
      </div>
    </div>
  )
}

/** Shared week view: one column per day. */
export function CalendarWeekView({
  cursor,
  today,
  eventsByDate,
  onSelectEvent,
}: {
  cursor: Date
  today: Date
  eventsByDate: Map<string, CalendarEventItem[]>
  onSelectEvent: (event: CalendarEventItem) => void
}) {
  const start = new Date(cursor.getFullYear(), cursor.getMonth(), cursor.getDate())
  start.setDate(start.getDate() - start.getDay())

  const days = Array.from({ length: 7 }, (_, index) => {
    const day = new Date(start)
    day.setDate(start.getDate() + index)
    return day
  })

  return (
    <div className="grid gap-3 sm:grid-cols-2 lg:grid-cols-4 xl:grid-cols-7">
      {days.map(day => {
        const dayEvents = eventsByDate.get(isoDate(day)) ?? []
        const isToday = isSameDay(day, today)
        return (
          <section
            key={isoDate(day)}
            className={`rounded-2xl border bg-white p-3 shadow-jpc ${isToday ? 'border-jpc-400' : 'border-line'}`}
            aria-label={day.toLocaleDateString('en-US', { weekday: 'long', month: 'long', day: 'numeric' })}
          >
            <header className={`mb-2 text-xs font-bold uppercase tracking-wider ${isToday ? 'text-jpc-700' : 'text-slate-500'}`}>
              {day.toLocaleDateString('en-US', { weekday: 'short', day: 'numeric', month: 'short' })}
              {isToday ? ' · Today' : ''}
            </header>
            {dayEvents.length === 0 ? (
              <p className="py-2 text-xs text-slate-400">No events.</p>
            ) : (
              <ul className="space-y-1.5">
                {dayEvents.map(event => (
                  <li key={`${event.id}-${isoDate(day)}`}>
                    <EventLine event={event} onClick={() => onSelectEvent(event)} />
                  </li>
                ))}
              </ul>
            )}
          </section>
        )
      })}
    </div>
  )
}

/** Shared single-day view. */
export function CalendarDayView({
  cursor,
  today,
  events,
  onSelectEvent,
}: {
  cursor: Date
  today: Date
  events: CalendarEventItem[]
  onSelectEvent: (event: CalendarEventItem) => void
}) {
  const isToday = isSameDay(cursor, today)

  return (
    <section className="overflow-hidden rounded-2xl border border-line bg-white shadow-jpc">
      <header className="flex flex-wrap items-center justify-between gap-2 border-b border-line px-4 py-3">
        <div>
          <h2 className="text-sm font-bold text-slate-900">
            {cursor.toLocaleDateString('en-US', { weekday: 'long', month: 'long', day: 'numeric', year: 'numeric' })}
          </h2>
          <p className="text-xs text-slate-500">
            {events.length} event{events.length === 1 ? '' : 's'}
            {isToday ? ' · Today' : ''}
          </p>
        </div>
      </header>

      {events.length === 0 ? (
        <p className="px-4 py-10 text-center text-sm text-slate-500">Nothing scheduled on this day.</p>
      ) : (
        <ul className="divide-y divide-line">
          {events.map(event => (
            <li key={event.id}>
              <EventRow event={event} onClick={() => onSelectEvent(event)} />
            </li>
          ))}
        </ul>
      )}
    </section>
  )
}

/** Shared agenda view: chronological list grouped by date. */
export function CalendarAgendaView({
  events,
  onSelectEvent,
}: {
  events: CalendarEventItem[]
  onSelectEvent: (event: CalendarEventItem) => void
}) {
  const groups = new Map<string, CalendarEventItem[]>()
  for (const event of events) {
    const key = event.start_date
    const list = groups.get(key)
    if (list) list.push(event)
    else groups.set(key, [event])
  }
  const dates = Array.from(groups.keys()).sort()

  if (dates.length === 0) {
    return (
      <div className="rounded-2xl border border-line bg-white p-10 text-center text-sm text-slate-500 shadow-jpc">
        No events in this period. Try another month or clear the filters.
      </div>
    )
  }

  return (
    <div className="space-y-3">
      {dates.map(date => (
        <section key={date} className="overflow-hidden rounded-2xl border border-line bg-white shadow-jpc">
          <header className="border-b border-line bg-mint-50 px-4 py-2.5">
            <h2 className="text-xs font-bold uppercase tracking-wider text-jpc-700">{formatEventDate(date)}</h2>
          </header>
          <ul className="divide-y divide-line">
            {(groups.get(date) ?? []).map(event => (
              <li key={`${event.id}-${date}`}>
                <EventRow event={event} onClick={() => onSelectEvent(event)} />
              </li>
            ))}
          </ul>
        </section>
      ))}
    </div>
  )
}

function EventLine({ event, onClick }: { event: CalendarEventItem; onClick: () => void }) {
  const style = styleForCategory(event.category)
  const time = event.all_day ? 'All day' : formatTimeRange(event)
  return (
    <button
      type="button"
      onClick={onClick}
      title={`${style.label}: ${event.title}`}
      className={`w-full rounded-lg px-2 py-1.5 text-left text-[11px] font-semibold ${style.chip}`}
    >
      <span className="flex items-center gap-1">
        <span className={`h-1.5 w-1.5 rounded-full ${style.dot}`} aria-hidden />
        <span className="truncate">{event.title}</span>
      </span>
      {time ? <span className="mt-0.5 block text-[10px] font-medium opacity-70">{time}</span> : null}
    </button>
  )
}

function EventRow({ event, onClick }: { event: CalendarEventItem; onClick: () => void }) {
  const style = styleForCategory(event.category)
  const time = formatTimeRange(event)

  return (
    <button
      type="button"
      onClick={onClick}
      className="flex w-full items-start gap-3 px-4 py-3 text-left transition-colors hover:bg-mint-50"
    >
      <span className={`mt-0.5 grid h-9 w-9 shrink-0 place-items-center rounded-xl border text-[11px] font-bold ${style.container}`}>
        {event.category_label.slice(0, 2).toUpperCase()}
      </span>
      <span className="min-w-0 flex-1">
        <span className="flex flex-wrap items-center gap-1.5">
          <span className={`rounded-full px-2 py-0.5 text-[10px] font-bold ${style.chip}`}>{event.category_label}</span>
          {event.employee ? <span className="text-[11px] text-slate-500">{event.employee}</span> : null}
        </span>
        <span className="mt-1 block truncate text-sm font-semibold text-slate-900">{event.title}</span>
        <span className="mt-0.5 flex flex-wrap items-center gap-x-3 gap-y-0.5 text-[11px] text-slate-500">
          <span>{formatEventDate(event.start_date)}</span>
          {time ? <span>{time}</span> : null}
          {event.location ? <span>{event.location}</span> : null}
        </span>
      </span>
      {event.status ? (
        <span className="rounded-full bg-slate-100 px-2 py-0.5 text-[10px] font-semibold capitalize text-slate-600">
          {event.status.replace(/_/g, ' ')}
        </span>
      ) : null}
    </button>
  )
}
