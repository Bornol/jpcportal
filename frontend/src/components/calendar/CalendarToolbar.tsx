import { ChevronLeft, ChevronRight } from 'lucide-react'
import type { CalendarViewMode } from './UnifiedSchoolCalendar'

const VIEWS: Array<{ key: CalendarViewMode; label: string }> = [
  { key: 'month', label: 'Month' },
  { key: 'week', label: 'Week' },
  { key: 'day', label: 'Day' },
  { key: 'agenda', label: 'Agenda' },
]

/**
 * Shared view switcher + period navigation. Identical on all four role pages.
 */
export function CalendarToolbar({
  view,
  title,
  loading,
  onViewChange,
  onPrevious,
  onToday,
  onNext,
}: {
  view: CalendarViewMode
  title: string
  loading: boolean
  onViewChange: (view: CalendarViewMode) => void
  onPrevious: () => void
  onToday: () => void
  onNext: () => void
}) {
  return (
    <div className="flex flex-col gap-3 rounded-2xl border border-line bg-white p-3 shadow-jpc lg:flex-row lg:items-center lg:justify-between">
      <div className="flex items-center gap-2">
        <div className="flex gap-1 rounded-xl bg-mint-100 p-1" role="tablist" aria-label="Calendar view">
          {VIEWS.map(item => (
            <button
              key={item.key}
              type="button"
              role="tab"
              aria-selected={view === item.key}
              onClick={() => onViewChange(item.key)}
              className={`rounded-lg px-3 py-1.5 text-xs font-bold transition ${
                view === item.key
                  ? 'bg-white text-jpc-700 shadow-sm'
                  : 'text-slate-500 hover:text-slate-800'
              }`}
            >
              {item.label}
            </button>
          ))}
        </div>
        <p className="ml-1 hidden text-sm font-bold text-slate-900 sm:block" aria-live="polite">
          {title}
          {loading ? <span className="ml-2 text-xs font-medium text-slate-400">Loading…</span> : null}
        </p>
      </div>

      <div className="flex items-center gap-2">
        <button
          type="button"
          onClick={onPrevious}
          aria-label="Previous period"
          className="grid h-9 w-9 place-items-center rounded-lg border border-line text-slate-600 hover:bg-mint-100"
        >
          <ChevronLeft size={17} />
        </button>
        <button
          type="button"
          onClick={onToday}
          className="rounded-lg bg-jpc-600 px-3 py-2 text-sm font-bold text-white hover:bg-jpc-700"
        >
          Today
        </button>
        <button
          type="button"
          onClick={onNext}
          aria-label="Next period"
          className="grid h-9 w-9 place-items-center rounded-lg border border-line text-slate-600 hover:bg-mint-100"
        >
          <ChevronRight size={17} />
        </button>
      </div>

      <p className="text-sm font-bold text-slate-900 sm:hidden" aria-live="polite">
        {title}
      </p>
    </div>
  )
}
