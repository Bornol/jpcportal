import { useState } from 'react'
import { useNavigate } from 'react-router-dom'
import {
  getAdminMonitoringOptions,
  getAdminTaskMonitoring,
  type TaskMonitoringSummary,
} from '../../services/adminDashboardService'
import { useAdminResource } from '../../hooks/useAdminResource'
import { PATHS } from '../../routes/paths'
import {
  AdminPage,
  Badge,
  Button,
  EmptyState,
  ErrorPanel,
  ExportButton,
  Field,
  FilterBar,
  LoadingPanel,
  Pagination,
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
import { DonutChart, type ChartDatum } from '../../components/admin/AdminCharts'

/**
 * Admin section 9 - Task monitoring.
 *
 * `days_overdue` is only non-zero for assignments that are still open past
 * their due date, so it must not be added to a count of completed-late work.
 */
export default function AdminTaskMonitoringPage() {
  const navigate = useNavigate()
  const [departmentId, setDepartmentId] = useState('')
  const [employeeId, setEmployeeId] = useState('')
  const [status, setStatus] = useState('')
  const [search, setSearch] = useState('')
  const [overdueOnly, setOverdueOnly] = useState(false)
  const [page, setPage] = useState(1)

  const options = useAdminResource(() => getAdminMonitoringOptions())
  const resource = useAdminResource(
    () =>
      getAdminTaskMonitoring({
        department_id: departmentId,
        employee_id: employeeId,
        status,
        search,
        overdue: overdueOnly ? 1 : '',
        page,
        per_page: 15,
      }),
    [departmentId, employeeId, status, search, overdueOnly, page],
  )

  const data = resource.data
  const summary: Partial<TaskMonitoringSummary> = data?.summary ?? {}

  const taskChart: ChartDatum[] = data
    ? [
        { key: 'completed', label: 'Completed', value: summary.completed ?? 0, colour: '#16a34a' },
        { key: 'in_progress', label: 'In progress', value: summary.in_progress ?? 0, colour: '#1d4ed8' },
        { key: 'not_started', label: 'Not started', value: summary.not_started ?? 0, colour: '#64748b' },
        { key: 'overdue', label: 'Overdue', value: summary.overdue ?? 0, colour: '#dc2626' },
      ]
    : []

  const completionRate =
    summary.total && summary.total > 0 ? (summary.completed ?? 0) / summary.total * 100 : null

  const apply = (setter: (value: string) => void) => (value: string) => {
    setter(value)
    setPage(1)
  }

  return (
    <AdminPage
      title="Task Monitoring"
      subtitle="Institution-wide view of every task assignment"
      actions={
        <>
          <Button onClick={() => navigate(PATHS.adminTaskCreate)}>+ Create Task</Button>
          <ExportButton
            exportKey="taskCompletion"
            filters={{ department_id: departmentId, employee_id: employeeId, status, search }}
          />
        </>
      }
    >
      <FilterBar>
        <Field label="Department">
          <Select
            value={departmentId}
            onChange={apply(setDepartmentId)}
            options={(options.data?.departments ?? []).map((d) => ({ value: d.id, label: d.name }))}
            placeholder="All departments"
          />
        </Field>
        <Field label="Employee">
          <Select
            value={employeeId}
            onChange={apply(setEmployeeId)}
            options={(options.data?.employees ?? []).map((e) => ({ value: e.id, label: e.name }))}
            placeholder="All employees"
          />
        </Field>
        <Field label="Status">
          <Select
            value={status}
            onChange={apply(setStatus)}
            options={options.data?.task_statuses ?? []}
            placeholder="All statuses"
          />
        </Field>
        <Field label="Search" className="flex-1 min-w-[180px]">
          <TextInput value={search} onChange={apply(setSearch)} placeholder="Task name or code" />
        </Field>
        <ButtonToggle
          active={overdueOnly}
          onChange={() => {
            setOverdueOnly((value) => !value)
            setPage(1)
          }}
        >
          Overdue only
        </ButtonToggle>
      </FilterBar>

      {resource.loading ? (
        <LoadingPanel label="Loading task monitoring" />
      ) : resource.error || !data ? (
        <ErrorPanel message={resource.error ?? 'Unable to load task monitoring.'} onRetry={resource.reload} />
      ) : (
        <div className="space-y-6">
          <div className="grid grid-cols-2 lg:grid-cols-5 gap-4">
            <StatCard
              label="Total Tasks"
              value={num(summary.total ?? data.meta.total ?? 0)}
              tone="info"
              size="large"
            />
            <StatCard
              label="Completed Tasks"
              value={num(summary.completed ?? 0)}
              tone="ok"
              size="large"
            />
            <StatCard
              label="In Progress Tasks"
              value={num(summary.in_progress ?? 0)}
              tone="warn"
              size="large"
            />
            <StatCard
              label="Not Started"
              value={num(summary.not_started ?? 0)}
              size="large"
            />
            <StatCard
              label="Overdue Tasks"
              value={num(summary.overdue ?? 0)}
              tone={(summary.overdue ?? 0) > 0 ? 'danger' : 'ok'}
              size="large"
            />
          </div>

          <Panel
            title="Task Completion Chart"
            description="Completion state for the current task filters"
            actions={<Badge tone="info">{num(data.meta.total)} assignments</Badge>}
          >
            <DonutChart
              data={taskChart}
              centreLabel="assignments"
              centreValue={num(summary.total ?? data.meta.total ?? 0)}
              layout="inline"
              size="large"
              emptyMessage="No task assignments recorded for these filters."
            />
          </Panel>

          <Panel title="Task Progress Table" description="Progress measures derived from live assignments">
            <Table>
              <thead>
                <tr>
                  <Th>Measure</Th>
                  <Th className="text-right">Count</Th>
                </tr>
              </thead>
              <tbody>
                <tr className="border-b border-slate-100">
                  <Td>Completed</Td>
                  <Td className="text-right tabular-nums font-bold text-emerald-700">
                    {num(summary.completed ?? 0)}
                  </Td>
                </tr>
                <tr className="border-b border-slate-100">
                  <Td>In progress</Td>
                  <Td className="text-right tabular-nums font-bold text-amber-700">
                    {num(summary.in_progress ?? 0)}
                  </Td>
                </tr>
                <tr className="border-b border-slate-100">
                  <Td>Not started</Td>
                  <Td className="text-right tabular-nums font-bold">{num(summary.not_started ?? 0)}</Td>
                </tr>
                <tr className="border-b border-slate-100">
                  <Td>Overdue</Td>
                  <Td className="text-right tabular-nums font-bold text-red-700">
                    {num(summary.overdue ?? 0)}
                  </Td>
                </tr>
                <tr>
                  <Td>Completion rate</Td>
                  <Td className="text-right tabular-nums font-bold">{pct(completionRate)}</Td>
                </tr>
              </tbody>
            </Table>
          </Panel>

          <Panel title="Employee Task Assignments" description={`${data.meta.total} assignments`}>
            {data.items.length === 0 ? (
              <EmptyState title="No assignments match these filters" message="Try clearing a filter to widen the search." />
            ) : (
              <>
                <Table>
                  <thead>
                    <tr>
                      <Th>Task</Th>
                      <Th>Assigned to</Th>
                      <Th>Department</Th>
                      <Th>Priority</Th>
                      <Th className="text-right">Progress</Th>
                      <Th>Status</Th>
                      <Th>Due</Th>
                      <Th className="text-right">Days overdue</Th>
                    </tr>
                  </thead>
                  <tbody>
                    {data.items.map((task) => (
                      <tr key={task.assignment_id} className="border-b border-slate-100 last:border-0">
                        <Td>
                          <p className="font-semibold text-slate-800">{task.task_name}</p>
                          <p className="text-[11px] text-slate-400">{task.task_code}</p>
                        </Td>
                        <Td>
                          <p className="text-slate-700">{task.assigned_to}</p>
                          <p className="text-[11px] text-slate-400">{task.employee_number}</p>
                        </Td>
                        <Td className="text-slate-500">{task.department}</Td>
                        <Td>
                          <Badge
                            tone={
                              task.priority === 'high' || task.priority === 'urgent'
                                ? 'danger'
                                : task.priority === 'medium'
                                  ? 'warn'
                                  : 'neutral'
                            }
                          >
                            {task.priority}
                          </Badge>
                        </Td>
                        <Td className="text-right tabular-nums font-bold">{pct(task.progress)}</Td>
                        <Td>
                          <StatusBadge status={task.status} />
                          {task.status !== task.raw_status ? (
                            <p className="text-[10px] text-slate-400 mt-1">raw: {task.raw_status}</p>
                          ) : null}
                        </Td>
                        <Td className="text-slate-500 text-xs">{shortDate(task.due_date)}</Td>
                        <Td className="text-right tabular-nums">
                          {task.days_overdue > 0 ? (
                            <Badge tone="danger">{task.days_overdue}d</Badge>
                          ) : (
                            <span className="text-slate-400">—</span>
                          )}
                        </Td>
                      </tr>
                    ))}
                  </tbody>
                </Table>
                <Pagination meta={data.meta} onPageChange={setPage} />
              </>
            )}
          </Panel>
        </div>
      )}
    </AdminPage>
  )
}

function ButtonToggle({
  active,
  onChange,
  children,
}: {
  active: boolean
  onChange: () => void
  children: React.ReactNode
}) {
  return (
    <button
      type="button"
      onClick={onChange}
      className={`px-4 py-2 rounded-lg text-sm font-bold border transition ${
        active
          ? 'bg-jpc-600 text-white border-jpc-600'
          : 'bg-white text-slate-700 border-slate-300 hover:bg-slate-50'
      }`}
    >
      {children}
    </button>
  )
}
