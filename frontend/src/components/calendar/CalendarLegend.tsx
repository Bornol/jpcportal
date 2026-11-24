import { CALENDAR_GROUPS } from './calendarConfig'

/**
 * Shared colour legend. The palette is imported from `calendarConfig.ts`, so
 * Admin, HR, Department Head and Employee can never drift apart.
 */
export function CalendarLegend() {
  return (
    <div className="flex flex-wrap items-center gap-x-4 gap-y-1.5" aria-label="Calendar colour legend">
      {CALENDAR_GROUPS.filter(group => group.key !== 'all').map(group => (
        <span key={group.key} className="flex items-center gap-1.5 text-[11px] font-medium text-slate-600">
          <span className={`h-2.5 w-2.5 rounded-sm ${group.dot}`} aria-hidden />
          {group.label}
        </span>
      ))}
    </div>
  )
}
