import { useCallback, useEffect, useState } from 'react'
import {
  assignDepartmentTargetEmployees,
  createDepartmentTarget,
  deleteDepartmentTarget,
  getDepartmentKpiTargets,
  getDepartmentTargetOptions,
  getDepartmentTargets,
  linkDepartmentTargetTask,
  unlinkDepartmentTargetTask,
  updateDepartmentTarget,
} from '../../services/departmentHeadService'
import type {
  DepartmentKpiTargetsData,
  DepartmentTarget,
  DepartmentTargetInput,
  DepartmentTargetOptions,
} from '../../services/departmentHeadService'
import type { KpiTargetItem } from '../../services/adminDashboardService'
import {
  Button,
  EmptyState,
  ErrorPanel,
  LoadingPanel,
  Modal,
  Pagination,
  Panel,
  Select,
  StatCard,
  StatusBadge,
  Table,
  Td,
  Th,
  num,
  pct,
  shortDate,
} from '../../components/admin/AdminUi'
import { ApiError } from '../../services/api'

const emptyForm = {
  target_name: '',
  target_description: '',
  department_plan_id: '',
  target_value: '100',
  unit: 'percent',
  start_date: '',
  end_date: '',
  status: 'active',
}

type FormState = typeof emptyForm

const messageOf = (error: unknown, fallback: string): string => {
  if (error instanceof Error && error.message) return error.message
  return fallback
}

/** Laravel returns `{ field: string[] }` inside the ApiError details. */
const fieldErrorsOf = (error: unknown): Record<string, string> => {
  if (!(error instanceof ApiError) || error.details === null || typeof error.details !== 'object') {
    return {}
  }

  return Object.entries(error.details as Record<string, unknown>).reduce<Record<string, string>>(
    (errors, [field, messages]) => {
      const first = Array.isArray(messages) ? messages[0] : messages
      if (typeof first === 'string' && first.length > 0) errors[field] = first
      return errors
    },
    {},
  )
}

const FieldError = ({ message }: { message?: string }) =>
  message ? <p className="mt-1 text-xs text-red-600">{message}</p> : null

export default function DepartmentTargetsPage() {
  const [targets, setTargets] = useState<DepartmentTarget[]>([])
  const [options, setOptions] = useState<DepartmentTargetOptions | null>(null)
  const [loading, setLoading] = useState(true)
  const [error, setError] = useState<string | null>(null)
  const [notice, setNotice] = useState<string | null>(null)
  const [busy, setBusy] = useState(false)

  const [formOpen, setFormOpen] = useState(false)
  const [editing, setEditing] = useState<DepartmentTarget | null>(null)
  const [form, setForm] = useState<FormState>(emptyForm)
  const [formErrors, setFormErrors] = useState<Record<string, string>>({})

  const [assignTarget, setAssignTarget] = useState<DepartmentTarget | null>(null)
  const [selectedEmployees, setSelectedEmployees] = useState<number[]>([])

  const [linkTarget, setLinkTarget] = useState<DepartmentTarget | null>(null)
  const [selectedTaskId, setSelectedTaskId] = useState('')

  // Department Head read-only view of the Admin KPI Target Register.
  // The data source is `employee_targets` — the same table the Admin page
  // reads — filtered server-side to this head's department.
  const [activeTab, setActiveTab] = useState<'register' | 'planning'>('register')
  const [registerData, setRegisterData] = useState<DepartmentKpiTargetsData | null>(null)
  const [registerLoading, setRegisterLoading] = useState(true)
  const [registerError, setRegisterError] = useState<string | null>(null)
  const [registerStatus, setRegisterStatus] = useState('')
  const [registerSearchInput, setRegisterSearchInput] = useState('')
  const [registerSearch, setRegisterSearch] = useState('')
  const [registerPage, setRegisterPage] = useState(1)
  const [viewTarget, setViewTarget] = useState<KpiTargetItem | null>(null)

  const loadRegister = useCallback(async () => {
    setRegisterLoading(true)
    setRegisterError(null)
    try {
      const response = await getDepartmentKpiTargets({
        status: registerStatus,
        search: registerSearch,
        page: registerPage,
        per_page: 15,
      })
      setRegisterData(response.data)
    } catch (cause) {
      setRegisterError(messageOf(cause, 'Failed to load department KPI targets.'))
    } finally {
      setRegisterLoading(false)
    }
  }, [registerStatus, registerSearch, registerPage])

  useEffect(() => {
    void loadRegister()
  }, [loadRegister])

  const load = useCallback(async () => {
    setLoading(true)
    setError(null)
    try {
      const [targetResponse, optionsResponse] = await Promise.all([
        getDepartmentTargets(),
        getDepartmentTargetOptions(),
      ])
      setTargets(targetResponse.data ?? [])
      setOptions(optionsResponse.data ?? null)
    } catch (cause) {
      setError(messageOf(cause, 'Failed to load department targets.'))
    } finally {
      setLoading(false)
    }
  }, [])

  useEffect(() => {
    void load()
  }, [load])

  const openCreate = () => {
    setEditing(null)
    // "No plan" is the explicit default; the API stores department_plan_id NULL.
    setForm({ ...emptyForm })
    setFormErrors({})
    setFormOpen(true)
  }

  const openEdit = (target: DepartmentTarget) => {
    setEditing(target)
    setForm({
      target_name: target.name,
      target_description: target.description ?? '',
      department_plan_id: target.department_plan_id ? String(target.department_plan_id) : '',
      target_value: target.configured_target === null ? '' : String(target.configured_target),
      unit: target.target_unit ?? 'percent',
      start_date: target.start_date ?? '',
      end_date: target.end_date ?? '',
      status: target.stored_status,
    })
    setFormErrors({})
    setFormOpen(true)
  }

  const submitForm = async () => {
    // Guard against double submissions from a fast double click.
    if (busy) return

    const validation: Record<string, string> = {}
    if (!form.target_name.trim()) validation.target_name = 'Target name is required.'
    if (form.end_date && form.start_date && form.end_date < form.start_date) {
      validation.end_date = 'Deadline cannot be before the start date.'
    }
    if (form.target_value !== '' && Number.isNaN(Number(form.target_value))) {
      validation.target_value = 'Target value must be a number.'
    }

    if (Object.keys(validation).length > 0) {
      setFormErrors(validation)
      setError('Please correct the highlighted fields.')
      setNotice(null)
      return
    }

    setBusy(true)
    setError(null)
    setNotice(null)
    setFormErrors({})
    try {
      const payload: DepartmentTargetInput = {
        target_name: form.target_name.trim(),
        target_description: form.target_description.trim() || null,
        // Empty selection means "No plan": send an explicit null, never 0.
        department_plan_id: form.department_plan_id ? Number(form.department_plan_id) : null,
        target_value: form.target_value === '' ? null : Number(form.target_value),
        unit: form.unit || null,
        start_date: form.start_date || null,
        end_date: form.end_date || null,
        status: form.status,
      }

      if (editing) {
        await updateDepartmentTarget(editing.id, payload)
        setNotice('Department KPI target updated successfully.')
      } else {
        await createDepartmentTarget(payload)
        setNotice('Department KPI target created successfully.')
      }

      setFormOpen(false)
      // Reload from the API so the list always reflects persisted MySQL data.
      await load()
    } catch (cause) {
      const errors = fieldErrorsOf(cause)
      setFormErrors(errors)
      setError(
        Object.keys(errors).length > 0
          ? 'Please correct the highlighted fields.'
          : messageOf(cause, 'Unable to save the department target.'),
      )
    } finally {
      setBusy(false)
    }
  }

  const setField = <K extends keyof FormState>(key: K, value: FormState[K]) => {
    setForm((current) => ({ ...current, [key]: value }))
    setFormErrors((current) => {
      if (!current[key]) return current
      const next = { ...current }
      delete next[key]
      return next
    })
  }

  const removeTarget = async (target: DepartmentTarget) => {
    if (!window.confirm(`Remove "${target.name}"? Linked tasks and history are preserved.`)) return
    setBusy(true)
    setError(null)
    try {
      await deleteDepartmentTarget(target.id)
      setNotice('Department target removed.')
      await load()
    } catch (cause) {
      setError(messageOf(cause, 'Unable to remove the department target.'))
    } finally {
      setBusy(false)
    }
  }

  const openAssign = (target: DepartmentTarget) => {
    setAssignTarget(target)
    setSelectedEmployees(target.assignees.map((assignee) => assignee.employee_id))
  }

  const submitAssign = async () => {
    if (!assignTarget || selectedEmployees.length === 0) return
    setBusy(true)
    setError(null)
    setNotice(null)
    try {
      const response = await assignDepartmentTargetEmployees(assignTarget.id, selectedEmployees)
      setNotice(
        `Employees assigned (${response.data.created} new, ${response.data.reused} already linked).`,
      )
      setAssignTarget(null)
      await load()
    } catch (cause) {
      setError(messageOf(cause, 'Unable to assign employees.'))
    } finally {
      setBusy(false)
    }
  }

  const openLink = (target: DepartmentTarget) => {
    setLinkTarget(target)
    setSelectedTaskId('')
  }

  const submitLink = async () => {
    if (!linkTarget || !selectedTaskId) return
    setBusy(true)
    setError(null)
    setNotice(null)
    try {
      await linkDepartmentTargetTask(linkTarget.id, Number(selectedTaskId))
      setNotice('Deliverable linked. Verified progress will update after approval.')
      setLinkTarget(null)
      await load()
    } catch (cause) {
      setError(messageOf(cause, 'Unable to link the deliverable.'))
    } finally {
      setBusy(false)
    }
  }

  const unlink = async (target: DepartmentTarget, taskId: number) => {
    setBusy(true)
    setError(null)
    try {
      await unlinkDepartmentTargetTask(target.id, taskId)
      setNotice('Deliverable unlinked.')
      await load()
    } catch (cause) {
      setError(messageOf(cause, 'Unable to unlink the deliverable.'))
    } finally {
      setBusy(false)
    }
  }

  const toggleEmployee = (employeeId: number) => {
    setSelectedEmployees((current) =>
      current.includes(employeeId) ? current.filter((id) => id !== employeeId) : [...current, employeeId],
    )
  }

  const linkableTasks = options?.tasks.filter(
    (task) => task.department_target_id === null || task.department_target_id === linkTarget?.id,
  ) ?? []

  return (
    <div className="p-6 space-y-6 max-w-7xl mx-auto">
      <div className="flex flex-col sm:flex-row sm:items-center justify-between gap-3">
        <div>
          <h1 className="text-2xl font-bold text-gray-900">Department KPI Targets</h1>
          <p className="text-sm text-gray-500 mt-0.5">
            {activeTab === 'register'
              ? `Admin-created KPI targets for employees in ${registerData?.department.name ?? 'your department'}.`
              : 'Official department KPIs linked to real deliverables. Progress counts verified (approved) deliverables only.'}
          </p>
        </div>
        {activeTab === 'planning' ? (
          <button
            type="button"
            onClick={openCreate}
            disabled={loading || busy}
            className="px-4 py-2 rounded-lg bg-blue-600 text-white text-sm font-bold hover:bg-blue-700 disabled:opacity-50"
          >
            + New KPI Target
          </button>
        ) : null}
      </div>

      <div className="flex gap-1 border-b border-gray-200" role="tablist">
        <button
          type="button"
          role="tab"
          aria-selected={activeTab === 'register'}
          onClick={() => setActiveTab('register')}
          className={`px-4 py-2 text-sm font-bold border-b-2 -mb-px ${
            activeTab === 'register'
              ? 'border-blue-600 text-blue-700'
              : 'border-transparent text-gray-500 hover:text-gray-800'
          }`}
        >
          KPI Targets
        </button>
        <button
          type="button"
          role="tab"
          aria-selected={activeTab === 'planning'}
          onClick={() => setActiveTab('planning')}
          className={`px-4 py-2 text-sm font-bold border-b-2 -mb-px ${
            activeTab === 'planning'
              ? 'border-blue-600 text-blue-700'
              : 'border-transparent text-gray-500 hover:text-gray-800'
          }`}
        >
          Department Planning
        </button>
      </div>

      {activeTab === 'register' ? (
        <DepartmentKpiRegister
          data={registerData}
          loading={registerLoading}
          error={registerError}
          status={registerStatus}
          searchInput={registerSearchInput}
          onStatusChange={(value) => {
            setRegisterStatus(value)
            setRegisterPage(1)
          }}
          onSearchInputChange={setRegisterSearchInput}
          onSearch={() => {
            setRegisterSearch(registerSearchInput.trim())
            setRegisterPage(1)
          }}
          onPageChange={setRegisterPage}
          onRetry={() => void loadRegister()}
          onView={setViewTarget}
        />
      ) : null}

      {activeTab === 'planning' ? (
        <>
      {error && <div className="bg-red-50 text-red-700 p-4 rounded-xl border border-red-200 text-sm">{error}</div>}
      {notice && <div className="bg-emerald-50 text-emerald-700 p-4 rounded-xl border border-emerald-200 text-sm">{notice}</div>}

      {loading ? (
        <div className="space-y-4">
          {[...Array(3)].map((_, i) => (
            <div key={i} className="h-28 bg-gray-100 rounded-2xl animate-pulse" />
          ))}
        </div>
      ) : targets.length === 0 ? (
        <div className="bg-white border border-gray-200 rounded-2xl p-12 text-center text-gray-500">
          <span className="text-4xl block mb-2">🎯</span>
          <p className="font-semibold">No department KPIs configured yet.</p>
          <p className="text-sm mt-1">Create a KPI, link its deliverables, and assign employees to start tracking verified progress.</p>
        </div>
      ) : (
        <div className="grid grid-cols-1 gap-4">
          {targets.map((target) => (
            <article key={target.id} className="bg-white border border-gray-200 rounded-2xl p-6 shadow-sm space-y-4">
              <div className="flex flex-col sm:flex-row justify-between items-start sm:items-center gap-2">
                <div>
                  <div className="flex items-center gap-2 flex-wrap">
                    <h3 className="font-bold text-gray-900 text-lg">{target.name}</h3>
                    <span
                      className={`text-xs px-2.5 py-0.5 rounded-full font-bold ${
                        target.status === 'Completed'
                          ? 'bg-emerald-100 text-emerald-700'
                          : target.is_at_risk
                            ? 'bg-red-100 text-red-700'
                            : target.status === 'Not Started'
                              ? 'bg-gray-100 text-gray-600'
                              : 'bg-blue-100 text-blue-700'
                      }`}
                    >
                      {target.status}
                    </span>
                  </div>
                  <p className="text-xs text-gray-400 mt-0.5">
                    {target.academic_year ? `Academic Year: ${target.academic_year} · ` : ''}
                    Deadline: {target.deadline ?? '—'} · Assigned employees: {target.employee_targets_count}
                  </p>
                  <p className="text-xs text-gray-500 mt-1">
                    {target.department_plan_title
                      ? `Plan: ${target.department_plan_title}`
                      : 'No plan linked'}
                    {' · '}Target: {target.configured_target ?? '—'}
                    {target.target_unit ? ` ${target.target_unit}` : ''}
                    {' · '}Period: {target.start_date ?? '—'} → {target.end_date ?? '—'}
                    {' · '}Status: {target.stored_status}
                  </p>
                </div>
                <div className="text-right">
                  <span className="text-2xl font-extrabold text-blue-600">{target.progress_percent}%</span>
                  <p className="text-[11px] text-gray-400">
                    {target.has_evidence ? `${target.deliverables_verified}/${target.deliverables_total} verified` : 'No deliverables linked'}
                  </p>
                </div>
              </div>

              {target.description && <p className="text-sm text-gray-600 leading-relaxed">{target.description}</p>}

              <div>
                <div className="flex justify-between text-xs text-gray-500 mb-1.5 font-medium">
                  <span>
                    Verified: <b>{target.deliverables_verified}</b> / {target.deliverables_total} deliverables
                  </span>
                  <span>
                    Pending verification: <b>{target.deliverables_pending}</b> · Remaining: <b>{target.remaining}</b>
                  </span>
                </div>
                <div className="w-full bg-gray-100 rounded-full h-3 overflow-hidden">
                  <div
                    className={`h-full rounded-full transition-all duration-500 ${
                      target.is_at_risk
                        ? 'bg-gradient-to-r from-orange-500 to-red-500'
                        : 'bg-gradient-to-r from-blue-600 to-indigo-600'
                    }`}
                    style={{ width: `${Math.min(100, target.progress_percent)}%` }}
                  />
                </div>
              </div>

              {target.assignees.length > 0 && (
                <div className="flex flex-wrap gap-1.5">
                  {target.assignees.map((assignee) => (
                    <span key={assignee.employee_target_id} className="text-[11px] bg-slate-100 text-slate-700 px-2 py-1 rounded-full">
                      {assignee.name || `Employee #${assignee.employee_id}`}
                    </span>
                  ))}
                </div>
              )}

              <div className="border-t border-gray-100 pt-3">
                <p className="text-xs font-bold uppercase tracking-wide text-gray-500 mb-2">Deliverables</p>
                {target.deliverables.length === 0 ? (
                  <p className="text-sm text-gray-400">No deliverables linked. Link an existing task to start tracking progress.</p>
                ) : (
                  <ul className="space-y-2">
                    {target.deliverables.map((deliverable) => (
                      <li key={deliverable.task_id} className="flex flex-col sm:flex-row sm:items-center justify-between gap-2 border border-gray-100 rounded-xl px-3 py-2">
                        <div className="min-w-0">
                          <p className="text-sm font-medium text-gray-800 truncate">{deliverable.title}</p>
                          <p className="text-[11px] text-gray-400">
                            {deliverable.task_code ?? `Task #${deliverable.task_id}`} · {deliverable.assignees.length} assignee(s)
                            {deliverable.due_date ? ` · due ${deliverable.due_date}` : ''}
                          </p>
                        </div>
                        <div className="flex items-center gap-2 shrink-0">
                          <span
                            className={`text-[11px] px-2 py-0.5 rounded-full font-semibold ${
                              deliverable.is_verified ? 'bg-emerald-100 text-emerald-700' : 'bg-amber-100 text-amber-700'
                            }`}
                          >
                            {deliverable.is_verified ? 'Verified' : 'Pending verification'}
                          </span>
                          <button
                            type="button"
                            onClick={() => void unlink(target, deliverable.task_id)}
                            disabled={busy}
                            className="text-[11px] text-red-600 hover:underline disabled:opacity-50"
                          >
                            Unlink
                          </button>
                        </div>
                      </li>
                    ))}
                  </ul>
                )}
              </div>

              <div className="flex flex-wrap gap-2">
                <button type="button" onClick={() => openEdit(target)} className="px-3 py-1.5 rounded-lg border border-gray-300 text-xs font-bold text-gray-700 hover:bg-gray-50">
                  Edit
                </button>
                <button type="button" onClick={() => openAssign(target)} className="px-3 py-1.5 rounded-lg border border-gray-300 text-xs font-bold text-gray-700 hover:bg-gray-50">
                  Assign employees
                </button>
                <button type="button" onClick={() => openLink(target)} className="px-3 py-1.5 rounded-lg border border-gray-300 text-xs font-bold text-gray-700 hover:bg-gray-50">
                  Link deliverable
                </button>
                <button type="button" onClick={() => void removeTarget(target)} className="px-3 py-1.5 rounded-lg border border-red-200 text-xs font-bold text-red-600 hover:bg-red-50">
                  Remove
                </button>
              </div>
            </article>
          ))}
        </div>
      )}
        </>
      ) : null}

      <Modal
        open={formOpen}
        title={editing ? 'Edit department KPI target' : 'Create department KPI target'}
        onClose={() => setFormOpen(false)}
        footer={
          <div className="flex justify-end gap-2">
            <button type="button" onClick={() => setFormOpen(false)} className="px-4 py-2 rounded-lg border border-gray-300 text-sm font-bold text-gray-700">
              Cancel
            </button>
            <button
              type="button"
              onClick={() => void submitForm()}
              disabled={busy}
              className="px-4 py-2 rounded-lg bg-blue-600 text-white text-sm font-bold disabled:opacity-50"
            >
              {busy ? 'Saving…' : 'Save target'}
            </button>
          </div>
        }
      >
        <div className="space-y-3">
          <label className="block">
            <span className="text-[11px] font-bold uppercase tracking-wide text-gray-500">Target name</span>
            <input
              className="mt-1 w-full rounded-lg border border-gray-300 px-3 py-2 text-sm"
              value={form.target_name}
              onChange={(e) => setField('target_name', e.target.value)}
              placeholder="e.g. Monthly Faculty Report Completion"
            />
            <FieldError message={formErrors.target_name} />
          </label>
          <label className="block">
            <span className="text-[11px] font-bold uppercase tracking-wide text-gray-500">Description</span>
            <textarea
              className="mt-1 w-full rounded-lg border border-gray-300 px-3 py-2 text-sm"
              rows={2}
              value={form.target_description}
              onChange={(e) => setField('target_description', e.target.value)}
            />
            <FieldError message={formErrors.target_description} />
          </label>
          <div className="grid grid-cols-1 sm:grid-cols-2 gap-3">
            <label className="block">
              <span className="text-[11px] font-bold uppercase tracking-wide text-gray-500">Department plan</span>
              <select
                className="mt-1 w-full rounded-lg border border-gray-300 px-3 py-2 text-sm"
                value={form.department_plan_id}
                onChange={(e) => setField('department_plan_id', e.target.value)}
              >
                <option value="">No plan</option>
                {options?.plans.map((plan) => (
                  <option key={plan.id} value={plan.id}>
                    {plan.title}{plan.academic_year ? ` (${plan.academic_year})` : ''}
                  </option>
                ))}
              </select>
              <FieldError message={formErrors.department_plan_id} />
            </label>
            <label className="block">
              <span className="text-[11px] font-bold uppercase tracking-wide text-gray-500">Status</span>
              <select
                className="mt-1 w-full rounded-lg border border-gray-300 px-3 py-2 text-sm"
                value={form.status}
                onChange={(e) => setField('status', e.target.value)}
              >
                {options?.statuses.map((status) => (
                  <option key={status.value} value={status.value}>{status.label}</option>
                ))}
              </select>
              <FieldError message={formErrors.status} />
            </label>
            <label className="block">
              <span className="text-[11px] font-bold uppercase tracking-wide text-gray-500">Target value</span>
              <input
                type="number"
                min={0}
                className="mt-1 w-full rounded-lg border border-gray-300 px-3 py-2 text-sm"
                value={form.target_value}
                onChange={(e) => setField('target_value', e.target.value)}
              />
              <FieldError message={formErrors.target_value} />
            </label>
            <label className="block">
              <span className="text-[11px] font-bold uppercase tracking-wide text-gray-500">Unit</span>
              <select
                className="mt-1 w-full rounded-lg border border-gray-300 px-3 py-2 text-sm"
                value={form.unit}
                onChange={(e) => setField('unit', e.target.value)}
              >
                {options?.units.map((unit) => (
                  <option key={unit.value} value={unit.value}>{unit.label}</option>
                ))}
              </select>
              <FieldError message={formErrors.unit} />
            </label>
            <label className="block">
              <span className="text-[11px] font-bold uppercase tracking-wide text-gray-500">Start date</span>
              <input
                type="date"
                className="mt-1 w-full rounded-lg border border-gray-300 px-3 py-2 text-sm"
                value={form.start_date}
                onChange={(e) => setField('start_date', e.target.value)}
              />
              <FieldError message={formErrors.start_date} />
            </label>
            <label className="block">
              <span className="text-[11px] font-bold uppercase tracking-wide text-gray-500">Deadline</span>
              <input
                type="date"
                className="mt-1 w-full rounded-lg border border-gray-300 px-3 py-2 text-sm"
                value={form.end_date}
                onChange={(e) => setField('end_date', e.target.value)}
              />
              <FieldError message={formErrors.end_date} />
            </label>
          </div>
        </div>
      </Modal>

      <Modal
        open={assignTarget !== null}
        title={`Assign employees · ${assignTarget?.name ?? ''}`}
        onClose={() => setAssignTarget(null)}
        footer={
          <div className="flex justify-end gap-2">
            <button type="button" onClick={() => setAssignTarget(null)} className="px-4 py-2 rounded-lg border border-gray-300 text-sm font-bold text-gray-700">
              Cancel
            </button>
            <button
              type="button"
              onClick={() => void submitAssign()}
              disabled={busy || selectedEmployees.length === 0}
              className="px-4 py-2 rounded-lg bg-blue-600 text-white text-sm font-bold disabled:opacity-50"
            >
              {busy ? 'Assigning…' : 'Assign'}
            </button>
          </div>
        }
      >
        {options?.employees.length ? (
          <ul className="space-y-1 max-h-72 overflow-y-auto">
            {options.employees.map((employee) => (
              <li key={employee.id}>
                <label className="flex items-center gap-2 rounded-lg px-2 py-1.5 hover:bg-gray-50 cursor-pointer">
                  <input
                    type="checkbox"
                    checked={selectedEmployees.includes(employee.id)}
                    onChange={() => toggleEmployee(employee.id)}
                  />
                  <span className="text-sm text-gray-800">{employee.name}</span>
                  <span className="text-[11px] text-gray-400">
                    {employee.employee_number}{employee.position ? ` · ${employee.position}` : ''}
                  </span>
                </label>
              </li>
            ))}
          </ul>
        ) : (
          <p className="text-sm text-gray-500">No employees are registered in this department.</p>
        )}
      </Modal>

      <Modal
        open={linkTarget !== null}
        title={`Link a deliverable · ${linkTarget?.name ?? ''}`}
        onClose={() => setLinkTarget(null)}
        footer={
          <div className="flex justify-end gap-2">
            <button type="button" onClick={() => setLinkTarget(null)} className="px-4 py-2 rounded-lg border border-gray-300 text-sm font-bold text-gray-700">
              Cancel
            </button>
            <button
              type="button"
              onClick={() => void submitLink()}
              disabled={busy || !selectedTaskId}
              className="px-4 py-2 rounded-lg bg-blue-600 text-white text-sm font-bold disabled:opacity-50"
            >
              {busy ? 'Linking…' : 'Link deliverable'}
            </button>
          </div>
        }
      >
        <label className="block">
          <span className="text-[11px] font-bold uppercase tracking-wide text-gray-500">Department task</span>
          <select
            className="mt-1 w-full rounded-lg border border-gray-300 px-3 py-2 text-sm"
            value={selectedTaskId}
            onChange={(e) => setSelectedTaskId(e.target.value)}
          >
            <option value="">Select a task…</option>
            {linkableTasks.map((task) => (
              <option key={task.id} value={task.id}>
                {task.title} · {task.status} · {task.assignments_count} assignee(s)
              </option>
            ))}
          </select>
        </label>
        <p className="mt-2 text-xs text-gray-400">
          Linking a task moves it under this KPI. A deliverable counts toward progress only after every assignee is approved.
        </p>
      </Modal>

      <Modal
        open={viewTarget !== null}
        title="KPI target details"
        onClose={() => setViewTarget(null)}
        footer={
          <div className="flex justify-end">
            <Button variant="secondary" onClick={() => setViewTarget(null)}>
              Close
            </Button>
          </div>
        }
      >
        {viewTarget ? (
          <dl className="grid grid-cols-1 gap-3 text-sm sm:grid-cols-2">
            <Detail label="Employee" value={viewTarget.employee_name} />
            <Detail label="Employee number" value={viewTarget.employee_number} />
            <Detail label="Department" value={viewTarget.department_name} />
            <Detail label="Derived status" value={viewTarget.derived_status} />
            <Detail label="KPI" value={viewTarget.kpi} className="sm:col-span-2" />
            <Detail label="Description" value={viewTarget.description ?? '—'} className="sm:col-span-2" />
            <Detail
              label="Target"
              value={`${num(viewTarget.target)}${viewTarget.target_unit ? ` ${viewTarget.target_unit}` : ''}`}
            />
            <Detail
              label="Actual"
              value={viewTarget.actual === null ? '— (no linked task data)' : num(viewTarget.actual)}
            />
            <Detail
              label="Achievement"
              value={`${pct(viewTarget.achievement_pct)} (${viewTarget.tasks_completed}/${viewTarget.tasks_total} tasks)`.trim()}
            />
            <Detail label="Tasks" value={`${viewTarget.tasks_completed} completed of ${viewTarget.tasks_total}`} />
            <Detail label="Period start" value={shortDate(viewTarget.start_date)} />
            <Detail label="Period end" value={shortDate(viewTarget.end_date)} />
          </dl>
        ) : null}
      </Modal>
    </div>
  )
}

function Detail({ label, value, className = '' }: { label: string; value: string; className?: string }) {
  return (
    <div className={className}>
      <dt className="text-[11px] font-bold uppercase tracking-wider text-gray-400">{label}</dt>
      <dd className="mt-0.5 text-sm text-gray-800">{value}</dd>
    </div>
  )
}

function DepartmentKpiRegister({
  data,
  loading,
  error,
  status,
  searchInput,
  onStatusChange,
  onSearchInputChange,
  onSearch,
  onPageChange,
  onRetry,
  onView,
}: {
  data: DepartmentKpiTargetsData | null
  loading: boolean
  error: string | null
  status: string
  searchInput: string
  onStatusChange: (value: string) => void
  onSearchInputChange: (value: string) => void
  onSearch: () => void
  onPageChange: (page: number) => void
  onRetry: () => void
  onView: (target: KpiTargetItem) => void
}) {
  if (loading && data === null) {
    return <LoadingPanel label="Loading department KPI targets" />
  }

  if (error) {
    return <ErrorPanel message={error} onRetry={onRetry} />
  }

  if (data === null) return null

  const total = data.summary.total_kpis

  return (
    <div className="space-y-6">
      <div className="grid grid-cols-1 items-stretch gap-4 sm:grid-cols-2 lg:grid-cols-5">
        <StatCard label="Total KPIs" value={num(total)} hint="Assigned in your department" />
        <StatCard
          label="Completed"
          value={num(data.summary.completed_targets)}
          tone="ok"
          hint={total > 0 ? `${Math.round((data.summary.completed_targets / total) * 100)}% of KPIs` : 'No KPIs'}
        />
        <StatCard
          label="In Progress"
          value={num(data.summary.in_progress_targets)}
          tone="info"
          hint={total > 0 ? `${Math.round((data.summary.in_progress_targets / total) * 100)}% of KPIs` : 'No KPIs'}
        />
        <StatCard
          label="Missed"
          value={num(data.summary.missed_targets)}
          tone={data.summary.missed_targets > 0 ? 'danger' : 'ok'}
          hint={total > 0 ? `${Math.round((data.summary.missed_targets / total) * 100)}% of KPIs` : 'No KPIs'}
        />
        <StatCard
          label="Not Started"
          value={num(data.summary.not_started_targets)}
          hint={total > 0 ? `${Math.round((data.summary.not_started_targets / total) * 100)}% of KPIs` : 'No KPIs'}
        />
      </div>

      <Panel
        title="KPI target register"
        description={`${data.meta.total} target${data.meta.total === 1 ? '' : 's'} in ${data.department.name}`}
      >
        <div className="mb-4 flex flex-col gap-3 sm:flex-row sm:items-end">
          <label className="block sm:w-56">
            <span className="text-[11px] font-bold uppercase tracking-wider text-slate-500">Derived status</span>
            <Select
              value={status}
              onChange={onStatusChange}
              options={[
                { value: 'completed', label: 'Completed' },
                { value: 'in_progress', label: 'In Progress' },
                { value: 'missed', label: 'Missed' },
                { value: 'not_started', label: 'Not Started' },
              ]}
              placeholder="All statuses"
            />
          </label>
          <label className="block flex-1">
            <span className="text-[11px] font-bold uppercase tracking-wider text-slate-500">Search</span>
            <div className="mt-1 flex gap-2">
              <input
                value={searchInput}
                onChange={(event) => onSearchInputChange(event.target.value)}
                onKeyDown={(event) => {
                  if (event.key === 'Enter') onSearch()
                }}
                placeholder="KPI title or description"
                className="w-full rounded-xl border border-slate-200 px-3 py-2 text-sm focus:border-jpc-400 focus:outline-none focus:ring-2 focus:ring-jpc-100"
              />
              <Button variant="secondary" onClick={onSearch}>
                Search
              </Button>
            </div>
          </label>
        </div>

        {data.items.length === 0 ? (
          <EmptyState
            title="No KPI targets in this view"
            message="Admin-created KPI targets assigned to employees of your department will appear here."
          />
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
                  <tr key={target.id} className="border-b border-slate-100 last:border-0">
                    <Td>
                      <p className="font-semibold text-slate-800">{target.employee_name}</p>
                      <p className="text-[11px] text-slate-400">{target.employee_number}</p>
                    </Td>
                    <Td className="text-slate-500">{target.department_name}</Td>
                    <Td>
                      <p className="font-medium text-slate-800">{target.kpi}</p>
                      {target.description ? (
                        <p className="max-w-xs text-[11px] text-slate-400">{target.description}</p>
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
                    <Td className="text-right font-bold tabular-nums">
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
                        <p className="mt-1 text-[10px] text-slate-400">stored: {target.stored_status}</p>
                      ) : null}
                    </Td>
                    <Td className="text-xs text-slate-500">{shortDate(target.end_date)}</Td>
                    <Td className="text-right">
                      <Button variant="ghost" onClick={() => onView(target)}>
                        View
                      </Button>
                    </Td>
                  </tr>
                ))}
              </tbody>
            </Table>
            <Pagination meta={data.meta} onPageChange={onPageChange} />
          </>
        )}
      </Panel>
    </div>
  )
}
