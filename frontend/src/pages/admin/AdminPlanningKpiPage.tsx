import { useMemo, useState } from 'react'
import {
  AdminPage,
  EmptyState,
  ErrorPanel,
  Field,
  FilterBar,
  LoadingPanel,
  Panel,
  Select,
  StatCard,
  StatusBadge,
  Table,
  Td,
  TextInput,
  Th,
  humanise,
  num,
  shortDate,
} from '../../components/admin/AdminUi'
import { useAdminResource } from '../../hooks/useAdminResource'
import { getPlanningOverview } from '../../services/adminDashboardService'
import type {
  AcademicYearItem,
  AnnualPlanItem,
  DepartmentPlanItem,
  EmployeeTargetItem,
} from '../../services/adminDashboardService'
import AdminKpiTargetsPage from './AdminKpiTargetsPage'
import TargetsPage from '../TargetsPage'

/**
 * Planning & KPI Targets — one tabbed surface over the existing planning
 * chain and the existing target registers.
 *
 * Nothing is duplicated: the first four tabs read GET /planning (academic
 * years → annual plans → department plans → employee targets), the Employee
 * Targets tab embeds the existing HR Targets management page, and the KPI tab
 * embeds the existing AdminKpiTargetsPage. Both embedded pages keep their own
 * endpoints, permissions and workflows untouched.
 */

export type PlanningTab = 'academic' | 'annual' | 'department' | 'employee' | 'kpi'

const TABS: Array<{ key: PlanningTab; label: string; description: string }> = [
  { key: 'academic', label: 'Academic Years', description: 'School-year windows and status' },
  { key: 'annual', label: 'Annual Plans', description: 'Institution and department annual plans' },
  { key: 'department', label: 'Department Plans', description: 'Department-level plans under each annual plan' },
  { key: 'employee', label: 'Employee Targets', description: 'Employee targets derived from the planning chain' },
  { key: 'kpi', label: 'KPI Targets', description: 'Measured KPI register with derived achievement' },
]

type SortKey = 'name' | 'date' | 'status' | 'targets'

const SORT_OPTIONS: Record<Exclude<PlanningTab, 'kpi'>, Array<{ value: SortKey; label: string }>> = {
  academic: [
    { value: 'date', label: 'Most recent start date' },
    { value: 'name', label: 'Name (A–Z)' },
    { value: 'status', label: 'Status' },
  ],
  annual: [
    { value: 'date', label: 'Newest plan' },
    { value: 'name', label: 'Title (A–Z)' },
    { value: 'status', label: 'Status' },
    { value: 'targets', label: 'Most employee targets' },
  ],
  department: [
    { value: 'date', label: 'Newest plan' },
    { value: 'name', label: 'Title (A–Z)' },
    { value: 'status', label: 'Status' },
  ],
  employee: [
    { value: 'date', label: 'Most recent start date' },
    { value: 'name', label: 'Title (A–Z)' },
    { value: 'status', label: 'Status' },
    { value: 'targets', label: 'Most linked tasks' },
  ],
}

const SEARCH_PLACEHOLDER: Record<Exclude<PlanningTab, 'kpi'>, string> = {
  academic: 'Search academic years…',
  annual: 'Search plans, year or department…',
  department: 'Search department plans…',
  employee: 'Search targets or employees…',
}

function includes(value: unknown, needle: string): boolean {
  return String(value ?? '').toLowerCase().includes(needle)
}

function sortRows<T>(rows: T[], pick: (row: T) => string | number | null): T[] {
  const sorted = [...rows]
  sorted.sort((a, b) => {
    const left = pick(a)
    const right = pick(b)
    if (typeof left === 'number' && typeof right === 'number') return right - left
    return String(left ?? '').localeCompare(String(right ?? ''))
  })
  return sorted
}

export default function AdminPlanningKpiPage({
  defaultTab = 'academic',
}: {
  defaultTab?: PlanningTab
} = {}) {
  const [tab, setTab] = useState<PlanningTab>(defaultTab)
  const [search, setSearch] = useState('')
  const [statusFilter, setStatusFilter] = useState('all')
  const [sort, setSort] = useState<SortKey>('date')

  const resource = useAdminResource(() => getPlanningOverview(), [])
  const data = resource.data

  const selectTab = (next: PlanningTab) => {
    setTab(next)
    setSearch('')
    setStatusFilter('all')
    setSort('date')
  }

  const query = search.trim().toLowerCase()

  const statusOptions = useMemo(() => {
    const rows =
      tab === 'academic'
        ? (data?.academic_years ?? [])
        : tab === 'annual'
          ? (data?.annual_plans ?? [])
          : (data?.department_plans ?? [])
    return [
      { value: 'all', label: 'All statuses' },
      ...Array.from(new Set(rows.map((row) => row.status))).map((status) => ({
        value: status,
        label: humanise(status),
      })),
    ]
  }, [tab, data?.academic_years, data?.annual_plans, data?.department_plans])

  const academicYears = useMemo<AcademicYearItem[]>(() => {
    const rows = (data?.academic_years ?? []).filter(
      (row) =>
        (statusFilter === 'all' || row.status === statusFilter) &&
        (!query || includes(row.name, query) || includes(row.status, query)),
    )
    return sortRows(rows, (row) =>
      sort === 'name' ? row.name : sort === 'status' ? row.status : row.start_date,
    )
  }, [data?.academic_years, query, sort, statusFilter])

  const annualPlans = useMemo<AnnualPlanItem[]>(() => {
    const rows = (data?.annual_plans ?? []).filter(
      (row) =>
        (statusFilter === 'all' || row.status === statusFilter) &&
        (!query ||
          includes(row.title, query) ||
          includes(row.description, query) ||
          includes(row.department?.name, query) ||
          includes(row.academic_year?.name, query) ||
          includes(row.status, query)),
    )
    return sortRows(rows, (row) => {
      if (sort === 'name') return row.title
      if (sort === 'status') return row.status
      if (sort === 'targets') return row.employee_targets_count
      return row.id
    })
  }, [data?.annual_plans, query, sort, statusFilter])

  const departmentPlans = useMemo<DepartmentPlanItem[]>(() => {
    const rows = (data?.department_plans ?? []).filter(
      (row) =>
        (statusFilter === 'all' || row.status === statusFilter) &&
        (!query ||
          includes(row.title, query) ||
          includes(row.department?.name, query) ||
          includes(row.annual_plan?.title, query) ||
          includes(row.status, query)),
    )
    return sortRows(rows, (row) => {
      if (sort === 'name') return row.title
      if (sort === 'status') return row.status
      return row.id
    })
  }, [data?.department_plans, query, sort, statusFilter])

  const employeeTargets = useMemo<EmployeeTargetItem[]>(() => {
    const rows = (data?.employee_targets ?? []).filter(
      (row) =>
        !query ||
        includes(row.title, query) ||
        includes(row.employee_name, query) ||
        includes(row.employee_number, query) ||
        includes(row.department_name, query) ||
        includes(row.status, query),
    )
    return sortRows(rows, (row) => {
      if (sort === 'name') return row.title
      if (sort === 'status') return row.status
      if (sort === 'targets') return row.tasks_count
      return row.start_date
    })
  }, [data?.employee_targets, query, sort])

  const summary = data?.summary
  const activeTargets = summary
    ? (summary.employee_targets_by_status.active ?? 0) +
      (summary.employee_targets_by_status.in_progress ?? 0)
    : 0

  return (
    <AdminPage
      title="Planning & KPI Targets"
      subtitle="Academic years, annual and department plans, employee targets and the KPI register in one place"
    >
      {resource.loading ? (
        <LoadingPanel label="Loading planning and KPI data" />
      ) : resource.error || !data ? (
        <ErrorPanel
          message={resource.error ?? 'Unable to load planning and KPI data.'}
          onRetry={resource.reload}
        />
      ) : (
        <div className="space-y-6">
          <div className="grid grid-cols-2 gap-4 lg:grid-cols-5">
            <StatCard label="Academic years" value={num(summary?.academic_years ?? 0)} />
            <StatCard
              label="Annual plans"
              value={num(summary?.annual_plans ?? 0)}
              hint={`${num(summary?.annual_plans_by_status.approved ?? 0)} approved`}
            />
            <StatCard label="Department plans" value={num(summary?.department_plans ?? 0)} />
            <StatCard
              label="Employee targets"
              value={num(summary?.employee_targets ?? 0)}
              hint={`${num(activeTargets)} active`}
              tone="info"
            />
            <StatCard
              label="Completed targets"
              value={num(summary?.employee_targets_by_status.completed ?? 0)}
              tone="ok"
            />
          </div>

          <div className="flex flex-wrap gap-1 border-b border-slate-200 pb-1" role="tablist" aria-label="Planning sections">
            {TABS.map((item) => (
              <button
                key={item.key}
                type="button"
                role="tab"
                aria-selected={tab === item.key}
                title={item.description}
                onClick={() => selectTab(item.key)}
                className={`rounded-t-lg border-b-2 px-3 py-2 text-sm font-bold transition ${
                  tab === item.key
                    ? 'border-jpc-600 bg-jpc-50/60 text-jpc-700'
                    : 'border-transparent text-slate-600 hover:bg-slate-50 hover:text-slate-900'
                }`}
              >
                {item.label}
              </button>
            ))}
          </div>

          {tab === 'kpi' ? (
            <AdminKpiTargetsPage embedded />
          ) : (
            <>
              <FilterBar>
                <Field label="Search" className="min-w-56 flex-1">
                  <TextInput
                    value={search}
                    onChange={setSearch}
                    placeholder={SEARCH_PLACEHOLDER[tab]}
                  />
                </Field>
                <Field label="Status">
                  <Select
                    value={statusFilter}
                    onChange={setStatusFilter}
                    options={statusOptions}
                  />
                </Field>
                <Field label="Sort by">
                  <Select
                    value={sort}
                    onChange={(value) => setSort(value as SortKey)}
                    options={SORT_OPTIONS[tab]}
                  />
                </Field>
              </FilterBar>

              {tab === 'academic' ? (
                <Panel title="Academic years" description={`${academicYears.length} of ${data.academic_years.length} shown`}>
                  {academicYears.length === 0 ? (
                    <EmptyState
                      title="No academic years match"
                      message="Clear the search, or check that the planning chain has been seeded."
                    />
                  ) : (
                    <Table>
                      <thead>
                        <tr>
                          <Th>Year</Th>
                          <Th>Start</Th>
                          <Th>End</Th>
                          <Th>Status</Th>
                        </tr>
                      </thead>
                      <tbody>
                        {academicYears.map((year) => (
                          <tr key={year.id} className="border-b border-slate-100 last:border-0">
                            <Td className="font-semibold text-slate-800">{year.name}</Td>
                            <Td className="text-xs text-slate-500">{shortDate(year.start_date)}</Td>
                            <Td className="text-xs text-slate-500">{shortDate(year.end_date)}</Td>
                            <Td><StatusBadge status={year.status} /></Td>
                          </tr>
                        ))}
                      </tbody>
                    </Table>
                  )}
                </Panel>
              ) : null}

              {tab === 'annual' ? (
                <Panel title="Annual plans" description={`${annualPlans.length} of ${data.annual_plans.length} shown`}>
                  {annualPlans.length === 0 ? (
                    <EmptyState title="No annual plans match" message="Clear the search to see every annual plan." />
                  ) : (
                    <Table>
                      <thead>
                        <tr>
                          <Th>Plan</Th>
                          <Th>Academic year</Th>
                          <Th>Department</Th>
                          <Th>Status</Th>
                          <Th className="text-right">Dept plans</Th>
                          <Th className="text-right">Targets</Th>
                        </tr>
                      </thead>
                      <tbody>
                        {annualPlans.map((plan) => (
                          <tr key={plan.id} className="border-b border-slate-100 last:border-0">
                            <Td>
                              <p className="font-semibold text-slate-800">{plan.title}</p>
                              {plan.description ? (
                                <p className="max-w-md text-[11px] text-slate-400">{plan.description}</p>
                              ) : null}
                            </Td>
                            <Td className="text-xs text-slate-500">{plan.academic_year?.name ?? '—'}</Td>
                            <Td className="text-slate-500">{plan.department?.name ?? '—'}</Td>
                            <Td><StatusBadge status={plan.status} /></Td>
                            <Td className="text-right tabular-nums">{num(plan.department_plans_count)}</Td>
                            <Td className="text-right tabular-nums">{num(plan.employee_targets_count)}</Td>
                          </tr>
                        ))}
                      </tbody>
                    </Table>
                  )}
                </Panel>
              ) : null}

              {tab === 'department' ? (
                <Panel title="Department plans" description={`${departmentPlans.length} of ${data.department_plans.length} shown`}>
                  {departmentPlans.length === 0 ? (
                    <EmptyState title="No department plans match" message="Clear the search to see every department plan." />
                  ) : (
                    <Table>
                      <thead>
                        <tr>
                          <Th>Plan</Th>
                          <Th>Department</Th>
                          <Th>Annual plan</Th>
                          <Th>Status</Th>
                        </tr>
                      </thead>
                      <tbody>
                        {departmentPlans.map((plan) => (
                          <tr key={plan.id} className="border-b border-slate-100 last:border-0">
                            <Td className="font-medium text-slate-800">{plan.title}</Td>
                            <Td className="text-slate-500">{plan.department?.name ?? '—'}</Td>
                            <Td className="text-xs text-slate-500">{plan.annual_plan?.title ?? '—'}</Td>
                            <Td><StatusBadge status={plan.status} /></Td>
                          </tr>
                        ))}
                      </tbody>
                    </Table>
                  )}
                </Panel>
              ) : null}

              {tab === 'employee' ? (
                <Panel title="Employee targets" description={`${employeeTargets.length} of ${data.employee_targets.length} shown`}>
                  {employeeTargets.length === 0 ? (
                    <EmptyState title="No employee targets match" message="Clear the search to see every employee target." />
                  ) : (
                    <Table>
                      <thead>
                        <tr>
                          <Th>Target</Th>
                          <Th>Employee</Th>
                          <Th>Department</Th>
                          <Th className="text-right">Value</Th>
                          <Th>Window</Th>
                          <Th className="text-right">Tasks</Th>
                          <Th>Status</Th>
                        </tr>
                      </thead>
                      <tbody>
                        {employeeTargets.map((target) => (
                          <tr key={target.id} className="border-b border-slate-100 last:border-0">
                            <Td className="font-medium text-slate-800">{target.title}</Td>
                            <Td>
                              <p className="text-slate-800">{target.employee_name ?? '—'}</p>
                              {target.employee_number ? (
                                <p className="text-[11px] text-slate-400">{target.employee_number}</p>
                              ) : null}
                            </Td>
                            <Td className="text-slate-500">{target.department_name ?? '—'}</Td>
                            <Td className="text-right tabular-nums">
                              {num(Number(target.target_value))}
                              {target.target_unit ? (
                                <span className="text-[11px] text-slate-400"> {target.target_unit}</span>
                              ) : null}
                            </Td>
                            <Td className="text-xs text-slate-500">
                              {shortDate(target.start_date)} &ndash; {shortDate(target.end_date)}
                            </Td>
                            <Td className="text-right tabular-nums">{num(target.tasks_count)}</Td>
                            <Td><StatusBadge status={target.status} /></Td>
                          </tr>
                        ))}
                      </tbody>
                    </Table>
                  )}
                </Panel>
              ) : null}

              {tab === 'employee' ? <TargetsPage embedded /> : null}
            </>
          )}
        </div>
      )}
    </AdminPage>
  )
}
