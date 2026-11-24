import { Search } from 'lucide-react'
import { CALENDAR_GROUPS } from './calendarConfig'
import type { CalendarGroupKey } from './calendarConfig'
import { humanise } from './calendarUtils'
import type {
  CalendarEmployeeOption,
  CalendarFilterOption,
} from '../../services/calendarService'

export interface CalendarFilterState {
  group: CalendarGroupKey
  search: string
  departmentId: string
  employeeId: string
  status: string
  priority: string
  from: string
  to: string
}

/**
 * Shared filter bar: category groups, free-text search, department, employee,
 * event status, task priority and an explicit date range. The backend still
 * applies role scoping; these filters only narrow what the user may already see.
 */
export function CalendarFilters({
  filters,
  onChange,
  counts,
  departments,
  employees,
  statuses,
  priorities,
  canFilterDepartment,
}: {
  filters: CalendarFilterState
  onChange: (patch: Partial<CalendarFilterState>) => void
  counts: Record<string, number>
  departments: CalendarFilterOption[]
  employees: CalendarEmployeeOption[]
  statuses: string[]
  priorities: string[]
  canFilterDepartment: boolean
}) {
  const selectClass =
    'rounded-xl border border-line bg-white px-3 py-2 text-sm text-slate-700 focus:border-jpc-500 focus:outline-none focus:ring-2 focus:ring-jpc-100'

  return (
    <section className="space-y-3 rounded-2xl border border-line bg-white p-3 shadow-jpc" aria-label="Calendar filters">
      <div className="flex flex-wrap gap-2">
        {CALENDAR_GROUPS.map(group => {
          const active = filters.group === group.key
          return (
            <button
              key={group.key}
              type="button"
              aria-pressed={active}
              onClick={() => onChange({ group: group.key })}
              className={`inline-flex items-center gap-1.5 rounded-full border px-3 py-1.5 text-xs font-semibold transition ${
                active
                  ? 'border-jpc-600 bg-jpc-600 text-white'
                  : 'border-line bg-white text-slate-600 hover:border-jpc-300 hover:text-jpc-700'
              }`}
            >
              <span className={`h-2 w-2 rounded-full ${group.dot}`} aria-hidden />
              {group.label}
              <span
                className={`rounded-full px-1.5 text-[10px] tabular-nums ${
                  active ? 'bg-white/20 text-white' : 'bg-mint-100 text-slate-500'
                }`}
              >
                {counts[group.key] ?? 0}
              </span>
            </button>
          )
        })}
      </div>

      <div className="grid gap-2 sm:grid-cols-2 lg:grid-cols-4 xl:grid-cols-6">
        <label className="relative sm:col-span-2">
          <span className="sr-only">Search events</span>
          <Search size={15} className="pointer-events-none absolute left-3 top-1/2 -translate-y-1/2 text-slate-400" />
          <input
            type="search"
            value={filters.search}
            onChange={event => onChange({ search: event.target.value })}
            placeholder="Search events, tasks, people…"
            className="w-full rounded-xl border border-line bg-white py-2 pl-9 pr-3 text-sm text-slate-800 focus:border-jpc-500 focus:outline-none focus:ring-2 focus:ring-jpc-100"
          />
        </label>

        {canFilterDepartment && departments.length > 0 ? (
          <label>
            <span className="sr-only">Department</span>
            <select
              value={filters.departmentId}
              onChange={event => onChange({ departmentId: event.target.value })}
              className={`w-full ${selectClass}`}
            >
              <option value="">All departments</option>
              {departments.map(department => (
                <option key={department.id} value={department.id}>{department.name}</option>
              ))}
            </select>
          </label>
        ) : null}

        {employees.length > 0 ? (
          <label>
            <span className="sr-only">Employee</span>
            <select
              value={filters.employeeId}
              onChange={event => onChange({ employeeId: event.target.value })}
              className={`w-full ${selectClass}`}
            >
              <option value="">All employees</option>
              {employees.map(employee => (
                <option key={employee.id} value={employee.id}>{employee.name}</option>
              ))}
            </select>
          </label>
        ) : null}

        <label>
          <span className="sr-only">Event status</span>
          <select
            value={filters.status}
            onChange={event => onChange({ status: event.target.value })}
            className={`w-full ${selectClass}`}
          >
            <option value="">Any status</option>
            {statuses.map(status => (
              <option key={status} value={status}>{humanise(status)}</option>
            ))}
          </select>
        </label>

        <label>
          <span className="sr-only">Task priority</span>
          <select
            value={filters.priority}
            onChange={event => onChange({ priority: event.target.value })}
            className={`w-full ${selectClass}`}
          >
            <option value="">Any priority</option>
            {priorities.map(priority => (
              <option key={priority} value={priority}>{humanise(priority)}</option>
            ))}
          </select>
        </label>

        <label>
          <span className="sr-only">From date</span>
          <input
            type="date"
            value={filters.from}
            onChange={event => onChange({ from: event.target.value })}
            className={`w-full ${selectClass}`}
            aria-label="From date"
          />
        </label>

        <label>
          <span className="sr-only">To date</span>
          <input
            type="date"
            value={filters.to}
            onChange={event => onChange({ to: event.target.value })}
            className={`w-full ${selectClass}`}
            aria-label="To date"
          />
        </label>
      </div>
    </section>
  )
}
