import { useMemo, useState } from 'react'
import {
  createAdminKpiTarget,
  getAdminKpiTargets,
  updateAdminKpiTarget,
} from '../../services/adminDashboardService'
import type { KpiTargetItem, KpiTargetPayload } from '../../services/adminDashboardService'
import { useAdminResource } from '../../hooks/useAdminResource'
import {
  AdminPage,
  Button,
  EmptyState,
  ErrorPanel,
  Field,
  FilterBar,
  LoadingPanel,
  Modal,
  Pagination,
  Panel,
  Select,
  StatCard,
  StatusBadge,
  Table,
  Td,
  Textarea,
  TextInput,
  Th,
  humanise,
  num,
  pct,
  shortDate,
} from '../../components/admin/AdminUi'
import { DonutChart } from '../../components/admin/AdminCharts'

/**
 * Admin section 6 - KPI targets.
 *
 * `EmployeeTarget` has no `actual_value` column, so the actual is derived from
 * the target's linked completed tasks and the achievement percentage is null
 * (rendered as "—", never 0%) when a target has no task data at all.
 *
 * Create/edit reuse the existing `employee_targets` table through the Admin KPI
 * endpoints. The form speaks institutionally (department, academic year,
 * responsible head); the backend resolves those to the annual-plan and employee
 * foreign keys the row requires.
 */

type DialogMode = 'create' | 'edit' | 'view'

interface FormState {
  title: string
  description: string
  department_id: string
  academic_year_id: string
  target_value: string
  target_unit: string
  start_date: string
  end_date: string
  department_head_id: string
}

const emptyForm: FormState = {
  title: '',
  description: '',
  department_id: '',
  academic_year_id: '',
  target_value: '',
  target_unit: '',
  start_date: '',
  end_date: '',
  department_head_id: '',
}

function formFromTarget(target: KpiTargetItem): FormState {
  return {
    title: target.kpi ?? '',
    description: target.description ?? '',
    department_id: target.department_id ? String(target.department_id) : '',
    academic_year_id: target.academic_year_id ? String(target.academic_year_id) : '',
    target_value: target.target === null || target.target === undefined ? '' : String(target.target),
    target_unit: target.target_unit ?? '',
    start_date: target.start_date ?? '',
    end_date: target.end_date ?? '',
    department_head_id: target.employee_id ? String(target.employee_id) : '',
  }
}

export default function AdminKpiTargetsPage() {
  const [departmentId, setDepartmentId] = useState('')
  const [academicYearId, setAcademicYearId] = useState('')
  const [status, setStatus] = useState('')
  const [page, setPage] = useState(1)

  const resource = useAdminResource(
    () =>
      getAdminKpiTargets({
        department_id: departmentId,
        academic_year_id: academicYearId,
        status,
        page,
        per_page: 15,
      }),
    [departmentId, academicYearId, status, page],
  )

  const data = resource.data
  const options = data?.options

  const [dialogOpen, setDialogOpen] = useState(false)
  const [dialogMode, setDialogMode] = useState<DialogMode>('create')
  const [editingId, setEditingId] = useState<number | null>(null)
  const [viewTarget, setViewTarget] = useState<KpiTargetItem | null>(null)
  const [form, setForm] = useState<FormState>(emptyForm)
  const [saving, setSaving] = useState(false)
  const [formError, setFormError] = useState<string | null>(null)
  const [notice, setNotice] = useState<string | null>(null)

  const resetPage = (setter: (value: string) => void) => (value: string) => {
    setter(value)
    setPage(1)
  }

  const departmentHeads = options?.department_heads ?? []

  const headsForDepartment = useMemo(() => {
    const filtered = form.department_id
      ? departmentHeads.filter((head) => String(head.department_id) === form.department_id)
      : departmentHeads

    // Historical rows may reference a former head who is no longer in the
    // current-head options. Keep them selectable while editing that row.
    if (
      form.department_head_id &&
      !filtered.some((head) => String(head.id) === form.department_head_id) &&
      viewTarget &&
      String(viewTarget.employee_id) === form.department_head_id
    ) {
      return [
        ...filtered,
        {
          id: viewTarget.employee_id,
          employee_id: viewTarget.employee_id,
          name: viewTarget.employee_name,
          employee_number: viewTarget.employee_number,
          department_id: viewTarget.department_id,
          department_name: viewTarget.department_name,
        },
      ]
    }

    return filtered
  }, [departmentHeads, form.department_id, form.department_head_id, viewTarget])

  const openCreate = () => {
    const activeYear = options?.academic_years.find((year) => year.status === 'active')
    setDialogMode('create')
    setEditingId(null)
    setViewTarget(null)
    setForm({ ...emptyForm, academic_year_id: activeYear ? String(activeYear.id) : '' })
    setFormError(null)
    setDialogOpen(true)
  }

  const openView = (target: KpiTargetItem) => {
    setDialogMode('view')
    setEditingId(target.id)
    setViewTarget(target)
    setForm(formFromTarget(target))
    setFormError(null)
    setDialogOpen(true)
  }

  const openEdit = (target: KpiTargetItem) => {
    setDialogMode('edit')
    setEditingId(target.id)
    setViewTarget(target)
    setForm(formFromTarget(target))
    setFormError(null)
    setDialogOpen(true)
  }

  const closeDialog = () => {
    if (saving) return
    setDialogOpen(false)
    setFormError(null)
  }

  const updateForm = <K extends keyof FormState>(key: K, value: FormState[K]) => {
    setForm((current) => {
      const next = { ...current, [key]: value }
      if (key === 'department_id') {
        const stillValid = departmentHeads.some(
          (head) => String(head.id) === next.department_head_id && String(head.department_id) === value,
        )
        if (!stillValid) next.department_head_id = ''
      }
      return next
    })
  }

  const validate = (): string | null => {
    if (!form.title.trim()) return 'Enter a KPI title.'
    if (!form.department_id) return 'Select a department.'
    if (!form.academic_year_id) return 'Select an academic year.'
    if (!form.target_value || Number(form.target_value) <= 0) return 'The target value must be greater than zero.'
    if (!form.target_unit.trim()) return 'Enter the target unit.'
    if (!form.start_date) return 'Set the start date.'
    if (!form.end_date) return 'Set the due date.'
    if (form.end_date < form.start_date) return 'The due date cannot fall before the start date.'
    if (!form.department_head_id) return 'Select the responsible department head.'
    return null
  }

  const save = async () => {
    setFormError(null)
    setNotice(null)

    const validationError = validate()
    if (validationError) {
      setFormError(validationError)
      return
    }

    const payload: KpiTargetPayload = {
      title: form.title.trim(),
      description: form.description.trim() ? form.description.trim() : null,
      department_id: Number(form.department_id),
      academic_year_id: Number(form.academic_year_id),
      target_value: Number(form.target_value),
      target_unit: form.target_unit.trim(),
      start_date: form.start_date,
      end_date: form.end_date,
      department_head_id: Number(form.department_head_id),
    }

    setSaving(true)
    try {
      if (dialogMode === 'create') {
        const response = await createAdminKpiTarget(payload)
        const created = response.data
        setNotice(`KPI target “${created.kpi}” was created and saved to the register.`)

        // Point the register at the new target's department/year so it is
        // immediately visible under the correct filters.
        if (created.department_id) setDepartmentId(String(created.department_id))
        if (created.academic_year_id) setAcademicYearId(String(created.academic_year_id))
        setStatus('')
        setPage(1)
      } else if (editingId !== null) {
        const response = await updateAdminKpiTarget(editingId, payload)
        setNotice(`KPI target “${response.data.kpi}” was updated.`)
      }

      setDialogOpen(false)
      setViewTarget(null)
      resource.reload()
    } catch (error) {
      setFormError(error instanceof Error ? error.message : 'The KPI target could not be saved.')
    } finally {
      setSaving(false)
    }
  }

  const showForm = dialogMode !== 'view'

  const totalKpis = data?.summary.total_kpis ?? 0
  const avgAchievement = data?.summary.avg_kpi_achievement ?? null
  const shareLabel = (count: number) =>
    totalKpis > 0 ? `${Math.round((count / totalKpis) * 100)}% of all KPIs` : 'No KPIs in this view'

  return (
    <AdminPage
      title="KPI Targets"
      subtitle="Institution KPI tracking with derived achievement"
      actions={
        <Button onClick={openCreate} disabled={!data}>
          + Create KPI Target
        </Button>
      }
    >
      {notice ? (
        <div className="rounded-xl border border-emerald-200 bg-emerald-50 px-4 py-3 text-sm font-medium text-emerald-800">
          {notice}
        </div>
      ) : null}

      <FilterBar>
        <Field label="Department">
          <Select
            value={departmentId}
            onChange={resetPage(setDepartmentId)}
            options={(options?.departments ?? []).map((d) => ({ value: d.id, label: d.name }))}
            placeholder="All departments"
          />
        </Field>
        <Field label="Academic year">
          <Select
            value={academicYearId}
            onChange={resetPage(setAcademicYearId)}
            options={(options?.academic_years ?? []).map((y) => ({ value: y.id, label: y.name }))}
            placeholder="All years"
          />
        </Field>
        <Field label="Derived status">
          <Select
            value={status}
            onChange={resetPage(setStatus)}
            options={options?.statuses ?? []}
            placeholder="All statuses"
          />
        </Field>
      </FilterBar>

      {resource.loading ? (
        <LoadingPanel label="Loading KPI targets" />
      ) : resource.error || !data ? (
        <ErrorPanel message={resource.error ?? 'Unable to load KPI targets.'} onRetry={resource.reload} />
      ) : (
        <div className="space-y-6">
          <div className="grid grid-cols-1 items-stretch gap-4 sm:grid-cols-2 lg:grid-cols-5">
            <StatCard
              label="Total KPIs"
              value={num(data.summary.total_kpis)}
              hint="Across the current filters"
            />
            <StatCard
              label="Completed"
              value={num(data.summary.completed_targets)}
              tone="ok"
              hint={shareLabel(data.summary.completed_targets)}
            />
            <StatCard
              label="In Progress"
              value={num(data.summary.in_progress_targets)}
              tone="info"
              hint={shareLabel(data.summary.in_progress_targets)}
            />
            <StatCard
              label="Missed"
              value={num(data.summary.missed_targets)}
              tone={data.summary.missed_targets > 0 ? 'danger' : 'ok'}
              hint={shareLabel(data.summary.missed_targets)}
            />
            <StatCard
              label="Not Started"
              value={num(data.summary.not_started_targets)}
              hint={shareLabel(data.summary.not_started_targets)}
            />
          </div>

          <div className="grid grid-cols-1 gap-6 lg:grid-cols-5">
            <Panel
              title="KPI Status Breakdown"
              description="Counts and share of KPIs in the current view"
              className="lg:col-span-2"
            >
              <DonutChart
                layout="stacked"
                showZeroValues
                data={[
                  {
                    key: 'completed',
                    label: 'Completed',
                    value: data.summary.completed_targets,
                    colour: '#16a34a',
                  },
                  {
                    key: 'in_progress',
                    label: 'In Progress',
                    value: data.summary.in_progress_targets,
                    colour: '#0284c7',
                  },
                  {
                    key: 'missed',
                    label: 'Missed',
                    value: data.summary.missed_targets,
                    colour: '#dc2626',
                  },
                  {
                    key: 'not_started',
                    label: 'Not Started',
                    value: data.summary.not_started_targets,
                    colour: '#94a3b8',
                  },
                ]}
                centreLabel="KPIs"
                centreValue={data.summary.total_kpis}
                emptyMessage="No KPI targets recorded."
              />
            </Panel>
            <Panel
              title="Average Achievement"
              description="Mean derived achievement across the listed KPIs"
              className="lg:col-span-3"
            >
              <div className="flex h-full flex-col gap-5">
                <div className="flex flex-wrap items-end justify-between gap-4">
                  <div>
                    <p className="text-[11px] font-bold uppercase tracking-wider text-slate-500">
                      Average achievement
                    </p>
                    <p
                      className={`mt-1 text-4xl font-black leading-none tabular-nums sm:text-5xl ${
                        avgAchievement === null ? 'text-slate-400' : 'text-jpc-600'
                      }`}
                    >
                      {pct(avgAchievement)}
                    </p>
                  </div>
                  <span className="rounded-full border border-slate-200 bg-slate-50 px-3 py-1 text-[11px] font-semibold text-slate-500">
                    0–100 scale
                  </span>
                </div>

                <div>
                  <div className="h-2.5 w-full overflow-hidden rounded-full bg-slate-100">
                    <div
                      className="h-full rounded-full bg-gradient-to-r from-jpc-500 to-jpc-700 transition-[width] duration-500"
                      style={{ width: `${Math.min(100, Math.max(0, avgAchievement ?? 0))}%` }}
                    />
                  </div>
                  <div className="mt-1 flex justify-between text-[10px] font-semibold uppercase tracking-wider text-slate-400">
                    <span>0%</span>
                    <span>100%</span>
                  </div>
                </div>

                <p className="text-sm leading-relaxed text-slate-600">
                  {avgAchievement === null
                    ? 'No achievement data yet — none of the listed targets have linked tasks.'
                    : 'Calculated only from targets that have linked task data, so KPIs without tasks never dilute the mean.'}
                </p>

                <div className="mt-auto rounded-xl border border-slate-200 bg-slate-50 px-4 py-3 text-xs leading-relaxed text-slate-600">
                  <p className="font-bold text-slate-700">How the actual is derived</p>
                  <p className="mt-1">
                    A KPI row has no stored actual value: the actual is the count of completed linked tasks, and
                    achievement is that count over the total linked tasks. Targets without linked tasks show
                    &ldquo;&mdash;&rdquo; instead of a misleading 0%.
                  </p>
                </div>
              </div>
            </Panel>
          </div>

          <Panel title="KPI target register" description={`${data.meta.total} targets`}>
            {data.items.length === 0 ? (
              <EmptyState title="No targets match these filters" message="Try clearing a filter to widen the search." />
            ) : (
              <>
                <Table>
                  <thead>
                    <tr>
                      <Th>Employee</Th>
                      <Th>Department</Th>
                      <Th>KPI</Th>
                      <Th className="text-right">Target</Th>
                      <Th className="text-right">Actual</Th>
                      <Th className="text-right">Achievement</Th>
                      <Th className="text-right">Tasks</Th>
                      <Th>Derived status</Th>
                      <Th>Period end</Th>
                      <Th className="text-right">Actions</Th>
                    </tr>
                  </thead>
                  <tbody>
                    {data.items.map((target) => (
                      <TargetRow key={target.id} target={target} onView={openView} onEdit={openEdit} />
                    ))}
                  </tbody>
                </Table>
                <Pagination meta={data.meta} onPageChange={setPage} />
              </>
            )}
          </Panel>
        </div>
      )}

      <Modal
        open={dialogOpen}
        title={
          dialogMode === 'create' ? 'Create KPI Target' : dialogMode === 'edit' ? 'Edit KPI Target' : 'KPI Target Details'
        }
        onClose={closeDialog}
        footer={
          showForm ? (
            <>
              <Button variant="secondary" onClick={closeDialog} disabled={saving}>
                Cancel
              </Button>
              <Button onClick={() => void save()} disabled={saving}>
                {saving ? 'Saving…' : dialogMode === 'create' ? 'Create KPI Target' : 'Save changes'}
              </Button>
            </>
          ) : (
            <>
              <Button variant="secondary" onClick={closeDialog}>
                Close
              </Button>
              {viewTarget ? <Button onClick={() => openEdit(viewTarget)}>Edit target</Button> : null}
            </>
          )
        }
      >
        {formError ? (
          <div role="alert" className="mb-4 rounded-lg border border-red-200 bg-red-50 px-3 py-2 text-sm text-red-800">
            {formError}
          </div>
        ) : null}

        {showForm ? (
          <div className="grid grid-cols-1 sm:grid-cols-2 gap-4">
            <Field label="KPI title" required className="sm:col-span-2">
              <TextInput value={form.title} onChange={(value) => updateForm('title', value)} placeholder="e.g. Submit monthly investigation reports on time" />
            </Field>

            <Field label="KPI description" className="sm:col-span-2">
              <Textarea
                value={form.description}
                onChange={(value) => updateForm('description', value)}
                placeholder="Describe what this KPI measures and how success is evidenced."
                rows={3}
              />
            </Field>

            <Field label="Department" required>
              <Select
                value={form.department_id}
                onChange={(value) => updateForm('department_id', value)}
                options={(options?.departments ?? []).map((d) => ({ value: d.id, label: d.name }))}
                placeholder="Select department"
              />
            </Field>

            <Field label="Academic year" required>
              <Select
                value={form.academic_year_id}
                onChange={(value) => updateForm('academic_year_id', value)}
                options={(options?.academic_years ?? []).map((y) => ({ value: y.id, label: y.name }))}
                placeholder="Select academic year"
              />
            </Field>

            <Field label="Target value" required hint="Must be greater than zero.">
              <TextInput
                type="number"
                value={form.target_value}
                onChange={(value) => updateForm('target_value', value)}
                placeholder="e.g. 12"
              />
            </Field>

            <Field label="Target unit" required hint="e.g. reports, %, tasks, hours">
              <TextInput value={form.target_unit} onChange={(value) => updateForm('target_unit', value)} placeholder="e.g. reports" />
            </Field>

            <Field label="Start date" required>
              <TextInput type="date" value={form.start_date} onChange={(value) => updateForm('start_date', value)} />
            </Field>

            <Field label="Due date" required>
              <TextInput type="date" value={form.end_date} onChange={(value) => updateForm('end_date', value)} />
            </Field>

            <Field
              label="Responsible department head"
              required
              className="sm:col-span-2"
              hint={
                form.department_id && headsForDepartment.length === 0
                  ? 'This department has no current department head assignment. Assign a head in Departments before creating its KPI targets.'
                  : 'Loaded from current department-head assignments.'
              }
            >
              <Select
                value={form.department_head_id}
                onChange={(value) => updateForm('department_head_id', value)}
                options={headsForDepartment.map((head) => ({
                  value: head.id,
                  label: `${head.name}${head.employee_number ? ` (${head.employee_number})` : ''}`,
                }))}
                placeholder={form.department_id ? 'Select responsible head' : 'Select a department first'}
              />
            </Field>
          </div>
        ) : viewTarget ? (
          <KpiTargetDetails target={viewTarget} />
        ) : (
          <LoadingPanel label="Loading KPI target" rows={2} />
        )}
      </Modal>
    </AdminPage>
  )
}

function KpiTargetDetails({ target }: { target: KpiTargetItem }) {
  const rows: Array<{ label: string; value: string }> = [
    { label: 'KPI title', value: target.kpi || '—' },
    { label: 'Description', value: target.description || '—' },
    { label: 'Department', value: target.department_name || '—' },
    { label: 'Academic year', value: target.academic_year_name || '—' },
    { label: 'Responsible department head', value: target.employee_name || '—' },
    { label: 'Employee number', value: target.employee_number || '—' },
    { label: 'Target', value: `${num(target.target)}${target.target_unit ? ` ${target.target_unit}` : ''}` },
    { label: 'Actual', value: target.actual === null ? '— (no linked task data)' : num(target.actual) },
    { label: 'Achievement', value: pct(target.achievement_pct) },
    { label: 'Linked tasks', value: `${num(target.tasks_completed)} of ${num(target.tasks_total)} completed` },
    { label: 'Start date', value: shortDate(target.start_date) },
    { label: 'Due date', value: shortDate(target.end_date) },
  ]

  return (
    <div className="space-y-4">
      <div className="flex flex-wrap items-center gap-2">
        <StatusBadge status={target.derived_status} />
        {target.derived_status !== target.stored_status ? (
          <span className="text-xs text-slate-500">Stored status: {humanise(target.stored_status)}</span>
        ) : null}
      </div>
      <dl className="divide-y divide-slate-100">
        {rows.map((row) => (
          <div key={row.label} className="grid grid-cols-1 sm:grid-cols-3 gap-1 py-2.5">
            <dt className="text-[11px] font-bold uppercase tracking-wider text-slate-500">{row.label}</dt>
            <dd className="sm:col-span-2 text-sm text-slate-800 break-words">{row.value}</dd>
          </div>
        ))}
      </dl>
    </div>
  )
}

function TargetRow({
  target,
  onView,
  onEdit,
}: {
  target: KpiTargetItem
  onView: (target: KpiTargetItem) => void
  onEdit: (target: KpiTargetItem) => void
}) {
  return (
    <tr className="border-b border-slate-100 last:border-0">
      <Td>
        <p className="font-semibold text-slate-800">{target.employee_name}</p>
        <p className="text-[11px] text-slate-400">{target.employee_number}</p>
      </Td>
      <Td className="text-slate-500">{target.department_name}</Td>
      <Td>
        <p className="font-medium text-slate-800">{target.kpi}</p>
        {target.description ? (
          <p className="text-[11px] text-slate-400 max-w-xs">{target.description}</p>
        ) : null}
      </Td>
      <Td className="text-right tabular-nums">
        {num(target.target)}
        {target.target_unit ? <span className="text-[11px] text-slate-400"> {target.target_unit}</span> : null}
      </Td>
      <Td className="text-right tabular-nums">
        {target.actual === null ? (
          <span className="text-slate-400" title="No linked task data">
            &mdash;
          </span>
        ) : (
          num(target.actual)
        )}
      </Td>
      <Td className="text-right tabular-nums font-bold">
        {pct(target.achievement_pct)}
        {target.tasks_total > 0 ? (
          <p className="text-[10px] font-normal text-slate-400">
            {target.tasks_completed}/{target.tasks_total} tasks
          </p>
        ) : null}
      </Td>
      <Td className="text-right tabular-nums">{num(target.tasks_total)}</Td>
      <Td>
        <StatusBadge status={target.derived_status} />
        {target.derived_status !== target.stored_status ? (
          <p className="text-[10px] text-slate-400 mt-1">stored: {target.stored_status}</p>
        ) : null}
      </Td>
      <Td className="text-slate-500 text-xs">{shortDate(target.end_date)}</Td>
      <Td className="text-right">
        <div className="flex justify-end gap-1">
          <button
            type="button"
            onClick={() => onView(target)}
            className="rounded-md px-2 py-1 text-xs font-bold text-slate-600 hover:bg-slate-100"
          >
            View
          </button>
          <button
            type="button"
            onClick={() => onEdit(target)}
            className="rounded-md px-2 py-1 text-xs font-bold text-jpc-700 hover:bg-jpc-50"
          >
            Edit
          </button>
        </div>
      </Td>
    </tr>
  )
}
