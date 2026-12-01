import { useState } from 'react'
import { useNavigate } from 'react-router-dom'
import { getAdminMonitoringOptions } from '../../services/adminDashboardService'
import { getAdminReports } from '../../services/adminPortalService'
import { getInstitutionReport } from '../../services/reportingService'
import { useAdminResource } from '../../hooks/useAdminResource'
import { adminReportDetailPath } from '../../routes/paths'
import {
  AdminPage,
  Badge,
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
  num,
  pct,
  shortDate,
} from '../../components/admin/AdminUi'
import { RankingBars } from '../../components/admin/AdminCharts'

interface DepartmentStatusRow {
  name: string
  total: number
  approved: number
  pending: number
  returned: number
  late: number
}

/**
 * Independent institution monitoring page.
 *
 * Every figure comes from the Phase 9 institution report endpoint or the
 * admin report register. No report-monitoring or task-monitoring endpoint is
 * called here, so this page only ever displays institution-scoped data.
 */
export default function AdminInstitutionMonitoringPage() {
  const navigate = useNavigate()
  const [academicYearId, setAcademicYearId] = useState('')
  const [departmentId, setDepartmentId] = useState('')
  const [status, setStatus] = useState('')
  const [search, setSearch] = useState('')
  const [fromDate, setFromDate] = useState('')
  const [toDate, setToDate] = useState('')

  const options = useAdminResource(() => getAdminMonitoringOptions())

  const selectedYear = options.data?.academic_years.find(
    (year) => String(year.id) === academicYearId,
  )
  const effectiveFrom = fromDate || selectedYear?.start_date || ''
  const effectiveTo = toDate || selectedYear?.end_date || ''

  const institution = useAdminResource(
    () =>
      getInstitutionReport({
        department_id: departmentId ? Number(departmentId) : undefined,
        academic_year_id: academicYearId ? Number(academicYearId) : undefined,
        start_date: effectiveFrom || undefined,
        end_date: effectiveTo || undefined,
      }),
    [departmentId, academicYearId, effectiveFrom, effectiveTo],
  )

  const reports = useAdminResource(
    () =>
      getAdminReports({
        department_id: departmentId,
        status: status || 'all',
        search,
      }),
    [departmentId, status, search],
  )

  const summary = institution.data?.summary

  const departmentRows = Object.values(
    (reports.data ?? []).reduce<Record<string, DepartmentStatusRow>>((groups, report) => {
      const name = report.department_name || 'Unassigned'
      if (!groups[name]) {
        groups[name] = { name, total: 0, approved: 0, pending: 0, returned: 0, late: 0 }
      }
      const row = groups[name]
      row.total += 1
      if (report.status === 'approved') row.approved += 1
      else if (
        report.status === 'submitted' ||
        report.status === 'under_review' ||
        report.status === 'pending'
      ) {
        row.pending += 1
      } else if (report.status === 'revision_required' || report.status === 'rejected') {
        row.returned += 1
      }
      if (report.is_late) row.late += 1
      return groups
    }, {}),
  ).sort((a, b) => b.total - a.total)

  const apply = (setter: (value: string) => void) => (value: string) => setter(value)

  const retryAll = () => {
    options.reload()
    institution.reload()
    reports.reload()
  }

  return (
    <AdminPage
      title="Institution Report Monitoring"
      subtitle="Institution-wide submissions, department status and performance analytics"
    >
      <FilterBar>
        <Field label="Academic Year" className="min-w-[170px]">
          <Select
            value={academicYearId}
            onChange={apply(setAcademicYearId)}
            options={(options.data?.academic_years ?? []).map((year) => ({
              value: year.id,
              label: year.name,
            }))}
            placeholder="All years"
          />
        </Field>
        <Field label="Department" className="min-w-[170px]">
          <Select
            value={departmentId}
            onChange={apply(setDepartmentId)}
            options={(options.data?.departments ?? []).map((department) => ({
              value: department.id,
              label: department.name,
            }))}
            placeholder="All departments"
          />
        </Field>
        <Field label="Institution" className="min-w-[170px]">
          <Select
            value={options.data?.institution?.name ? 'institution' : ''}
            onChange={() => undefined}
            options={
              options.data?.institution?.name
                ? [{ value: 'institution', label: options.data.institution.name }]
                : []
            }
          />
        </Field>
        <Field label="Status" className="min-w-[150px]">
          <Select
            value={status}
            onChange={apply(setStatus)}
            options={options.data?.report_statuses ?? []}
            placeholder="All statuses"
          />
        </Field>
        <Field label="From" className="min-w-[150px]">
          <TextInput type="date" value={fromDate} onChange={apply(setFromDate)} />
        </Field>
        <Field label="To" className="min-w-[150px]">
          <TextInput type="date" value={toDate} onChange={apply(setToDate)} />
        </Field>
        <Field label="Search" className="min-w-[180px] flex-1">
          <TextInput value={search} onChange={apply(setSearch)} placeholder="Report or department" />
        </Field>
      </FilterBar>

      {options.loading || institution.loading || reports.loading ? (
        <LoadingPanel label="Loading institution monitoring" rows={4} />
      ) : options.error || institution.error || reports.error || !institution.data ? (
        <ErrorPanel
          message={
            institution.error ??
            reports.error ??
            options.error ??
            'Unable to load institution monitoring.'
          }
          onRetry={retryAll}
        />
      ) : (
        <div className="space-y-6">
          <div className="grid grid-cols-2 lg:grid-cols-4 gap-4">
            <StatCard
              label="Total Institutions"
              value={num(options.data?.institution?.name ? 1 : 0)}
              hint={options.data?.institution?.name ?? 'Institution not configured'}
              tone="info"
              size="large"
            />
            <StatCard
              label="Institution Reports"
              value={num(summary?.reports_submitted ?? 0)}
              tone="info"
              size="large"
            />
            <StatCard
              label="Institution Performance"
              value={pct(summary?.task_completion_rate ?? null)}
              tone="ok"
              hint={`Approval ${pct(summary?.approval_rate ?? null)}`}
              size="large"
            />
            <StatCard
              label="Total Departments"
              value={num(summary?.total_departments ?? 0)}
              size="large"
            />
          </div>

          <Panel
            title="Institution Report Register"
            description={`${num(summary?.reports_submitted ?? 0)} reports submitted institution-wide`}
            actions={<Badge tone="info">Live records</Badge>}
          >
            {reports.data?.length === 0 ? (
              <EmptyState title="No institution reports match these filters" />
            ) : (
              <div className="overflow-x-auto">
                <Table>
                  <thead>
                    <tr>
                      <Th>Report</Th>
                      <Th>Department</Th>
                      <Th>Status</Th>
                      <Th>Due</Th>
                      <Th className="text-right">Action</Th>
                    </tr>
                  </thead>
                  <tbody>
                    {(reports.data ?? []).map((report) => (
                      <tr key={report.id} className="border-b border-slate-100 last:border-0">
                        <Td>
                          <p className="font-semibold text-slate-800">{report.title}</p>
                          <p className="text-[11px] text-slate-400">v{report.version}</p>
                        </Td>
                        <Td className="text-xs">{report.department_name}</Td>
                        <Td>
                          <StatusBadge status={report.status} />
                        </Td>
                        <Td className="text-xs text-slate-500">{shortDate(report.deadline)}</Td>
                        <Td className="text-right">
                          <button
                            type="button"
                            onClick={() => navigate(adminReportDetailPath(report.id))}
                            className="px-2 py-1 rounded-md text-[10px] font-bold border border-jpc-200 bg-jpc-50 text-jpc-700 hover:bg-jpc-100"
                          >
                            Inspect
                          </button>
                        </Td>
                      </tr>
                    ))}
                  </tbody>
                </Table>
              </div>
            )}
          </Panel>

          <Panel
            title="Department Report Status"
            description="Live submission state grouped by department"
            actions={<Badge tone="purple">{num(departmentRows.length)} departments</Badge>}
          >
            {departmentRows.length === 0 ? (
              <EmptyState title="No department submissions match these filters" />
            ) : (
              <div className="overflow-x-auto">
                <Table>
                  <thead>
                    <tr>
                      <Th>Department</Th>
                      <Th className="text-right">Reports</Th>
                      <Th className="text-right">Approved</Th>
                      <Th className="text-right">Pending</Th>
                      <Th className="text-right">Returned</Th>
                      <Th className="text-right">Late</Th>
                    </tr>
                  </thead>
                  <tbody>
                    {departmentRows.map((row) => (
                      <tr key={row.name} className="border-b border-slate-100 last:border-0">
                        <Td className="font-semibold text-slate-800">{row.name}</Td>
                        <Td className="text-right tabular-nums font-bold">{num(row.total)}</Td>
                        <Td className="text-right tabular-nums font-bold text-emerald-700">
                          {num(row.approved)}
                        </Td>
                        <Td className="text-right tabular-nums font-bold text-amber-700">
                          {num(row.pending)}
                        </Td>
                        <Td className="text-right tabular-nums font-bold text-red-700">
                          {num(row.returned)}
                        </Td>
                        <Td className="text-right tabular-nums font-bold text-red-700">
                          {num(row.late)}
                        </Td>
                      </tr>
                    ))}
                  </tbody>
                </Table>
              </div>
            )}
          </Panel>

          <Panel
            title="Institution Performance Analytics"
            description="Computed from the same live institution and department records"
            actions={<Badge tone="ok">Computed metrics</Badge>}
          >
            <div className="grid gap-6 lg:grid-cols-2">
              <div>
                <h3 className="text-xs font-bold uppercase tracking-wider text-slate-700 mb-4">
                  Institution Comparison Chart
                </h3>
                <RankingBars
                  rows={departmentRows.map((row) => ({
                    key: row.name,
                    label: row.name,
                    value: row.total,
                  }))}
                  size="large"
                  emptyMessage="No department submissions recorded for these filters."
                />
              </div>
              <div>
                <h3 className="text-xs font-bold uppercase tracking-wider text-slate-700 mb-4">
                  Institution Report Statistics
                </h3>
                <Table>
                  <thead>
                    <tr>
                      <Th>Measure</Th>
                      <Th className="text-right">Value</Th>
                    </tr>
                  </thead>
                  <tbody>
                    <tr className="border-b border-slate-100">
                      <Td>Reports expected</Td>
                      <Td className="text-right tabular-nums font-bold">
                        {num(summary?.reports_expected ?? 0)}
                      </Td>
                    </tr>
                    <tr className="border-b border-slate-100">
                      <Td>Reports submitted</Td>
                      <Td className="text-right tabular-nums font-bold">
                        {num(summary?.reports_submitted ?? 0)}
                      </Td>
                    </tr>
                    <tr className="border-b border-slate-100">
                      <Td>Late reports</Td>
                      <Td className="text-right tabular-nums font-bold text-red-700">
                        {num(summary?.late_reports ?? 0)}
                      </Td>
                    </tr>
                    <tr className="border-b border-slate-100">
                      <Td>Awaiting action</Td>
                      <Td className="text-right tabular-nums font-bold text-amber-700">
                        {num(summary?.awaiting_action ?? 0)}
                      </Td>
                    </tr>
                    <tr className="border-b border-slate-100">
                      <Td>Task completion</Td>
                      <Td className="text-right tabular-nums font-bold">
                        {pct(summary?.task_completion_rate ?? null)}
                      </Td>
                    </tr>
                    <tr className="border-b border-slate-100">
                      <Td>Approval rate</Td>
                      <Td className="text-right tabular-nums font-bold">
                        {pct(summary?.approval_rate ?? null)}
                      </Td>
                    </tr>
                    <tr className="border-b border-slate-100">
                      <Td>On-time rate</Td>
                      <Td className="text-right tabular-nums font-bold">
                        {pct(summary?.on_time_rate ?? null)}
                      </Td>
                    </tr>
                    <tr className="border-b border-slate-100">
                      <Td>Target achievement</Td>
                      <Td className="text-right tabular-nums font-bold">
                        {pct(summary?.target_achievement_rate ?? null)}
                      </Td>
                    </tr>
                    <tr>
                      <Td>Average productivity</Td>
                      <Td className="text-right tabular-nums font-bold">
                        {pct(summary?.average_productivity ?? null)}
                      </Td>
                    </tr>
                  </tbody>
                </Table>
              </div>
            </div>
          </Panel>
        </div>
      )}
    </AdminPage>
  )
}
