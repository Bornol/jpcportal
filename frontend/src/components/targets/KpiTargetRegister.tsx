import type { ReactNode } from 'react'
import {
  EmptyState,
  StatusBadge,
  Table,
  Td,
  Th,
  num,
  pct,
  shortDate,
} from '../admin/AdminUi'
import type { KpiTargetItem } from '../../services/adminDashboardService'
import type { HrTargetItem } from '../../services/targetService'
import type { EmployeeTargetItem } from '../../services/employeePortalService'

/**
 * One normalized view of the single `employee_targets` record.
 *
 * Admin, HR, Department Head and Employee portals all read the same database
 * rows. Their API responses use different field names, so this module adapts
 * each response to one view model and one presentational register instead of
 * maintaining three near-identical tables in the page components.
 */
export type KpiTargetRole = 'admin' | 'hr' | 'department_head' | 'employee'

export interface KpiTargetCapabilities {
  view: boolean
  create: boolean
  edit: boolean
  delete: boolean
  manageEmployeeTasks: boolean
  reviewReports: boolean
  manageOwnProgress: boolean
}

export interface UnifiedKpiTarget {
  id: number
  title: string
  description: string | null
  annualPlanId: number | null
  academicYearId: number | null
  academicYearName: string | null
  employeeId: number | null
  employeeName: string | null
  employeeNumber: string | null
  departmentId: number | null
  departmentName: string | null
  period: string | null
  targetValue: number | null
  targetUnit: string | null
  /** Null when the target has no task data; never coerced to zero. */
  actualValue: number | null
  /** Admin/HR achievement from tasks, or the employee workspace progress. */
  progressPct: number | null
  progressSource: string | null
  tasksTotal: number
  tasksCompleted: number
  status: string
  storedStatus: string
  startDate: string | null
  endDate: string | null
  source: 'admin' | 'hr' | 'employee'
}

const text = (value: string | null | undefined): string | null =>
  value === null || value === undefined || value === '' ? null : value

export function kpiTargetCapabilities(role: KpiTargetRole): KpiTargetCapabilities {
  switch (role) {
    case 'admin':
      return {
        view: true,
        create: true,
        edit: true,
        delete: true,
        manageEmployeeTasks: true,
        reviewReports: true,
        manageOwnProgress: false,
      }
    case 'hr':
      return {
        view: true,
        create: true,
        edit: true,
        delete: true,
        manageEmployeeTasks: false,
        reviewReports: true,
        manageOwnProgress: false,
      }
    case 'department_head':
      return {
        view: true,
        create: false,
        edit: false,
        delete: false,
        manageEmployeeTasks: true,
        reviewReports: true,
        manageOwnProgress: false,
      }
    case 'employee':
      return {
        view: true,
        create: false,
        edit: false,
        delete: false,
        manageEmployeeTasks: false,
        reviewReports: false,
        manageOwnProgress: true,
      }
  }
}

type RegisterTarget = KpiTargetItem | HrTargetItem

function normaliseRegisterTarget(
  target: RegisterTarget,
  source: 'admin' | 'hr',
): UnifiedKpiTarget {
  const academicYearName = 'academic_year_name' in target ? text(target.academic_year_name) : null

  return {
    id: target.id,
    title: text(target.kpi) ?? 'Untitled KPI target',
    description: text(target.description),
    annualPlanId: target.annual_plan_id ?? null,
    academicYearId: 'academic_year_id' in target ? target.academic_year_id ?? null : null,
    academicYearName,
    employeeId: target.employee_id ?? null,
    employeeName: text(target.employee_name),
    employeeNumber: text(target.employee_number),
    departmentId: target.department_id ?? null,
    departmentName: text(target.department_name),
    period: text(target.period) ?? academicYearName,
    targetValue: target.target ?? null,
    targetUnit: text(target.target_unit),
    actualValue: target.actual ?? null,
    progressPct: target.achievement_pct ?? null,
    progressSource: target.tasks_total > 0 ? 'tasks' : null,
    tasksTotal: target.tasks_total,
    tasksCompleted: target.tasks_completed,
    status: target.derived_status,
    storedStatus: target.stored_status,
    startDate: target.start_date ?? null,
    endDate: target.end_date ?? null,
    source,
  }
}

/** Admin and Department Head registers receive the same decorated row shape. */
export function normaliseAdminKpiTarget(target: KpiTargetItem): UnifiedKpiTarget {
  return normaliseRegisterTarget(target, 'admin')
}

/** HR and the embedded Admin planning register receive the same row shape. */
export function normaliseHrTarget(target: HrTargetItem): UnifiedKpiTarget {
  return normaliseRegisterTarget(target, 'hr')
}

export function normaliseEmployeeTarget(target: EmployeeTargetItem): UnifiedKpiTarget {
  const hasProgress = target.progress !== null && target.progress !== undefined

  return {
    id: target.id,
    title: text(target.title) ?? 'Untitled target',
    description: text(target.description),
    annualPlanId: null,
    academicYearId: null,
    academicYearName: null,
    employeeId: null,
    employeeName: text(target.assigned_employee),
    employeeNumber: text(target.employee_number),
    departmentId: null,
    departmentName: text(target.assigned_department),
    period: text(target.target_period),
    targetValue: target.target_value ?? null,
    targetUnit: text(target.target_unit) ?? text(target.metric),
    actualValue: hasProgress ? target.actual_value : null,
    progressPct: target.completion_percentage ?? target.progress ?? null,
    progressSource: target.progress_source,
    tasksTotal: target.tasks_total ?? 0,
    tasksCompleted: target.tasks_completed ?? 0,
    status: target.derived_status ?? target.status,
    storedStatus: target.status,
    startDate: target.start_date ?? null,
    endDate: target.end_date ?? null,
    source: 'employee',
  }
}

function targetValue(value: number | null, unit: string | null): string {
  if (value === null) return '—'
  return `${num(value)}${unit ? ` ${unit}` : ''}`
}

function progressBar(value: number | null): ReactNode {
  return (
    <div className="flex items-center justify-end gap-2">
      <div className="h-1.5 w-16 overflow-hidden rounded-full bg-slate-100">
        <div
          className={`h-full rounded-full ${progressTone(value)}`}
          style={{ width: `${Math.min(Math.max(value ?? 0, 0), 100)}%` }}
        />
      </div>
      <span className="font-semibold tabular-nums">
        {value === null ? '—' : pct(value, 0)}
      </span>
    </div>
  )
}

function progressTone(value: number | null): string {
  if (value === null) return 'bg-slate-300'
  if (value >= 100) return 'bg-emerald-500'
  if (value >= 50) return 'bg-jpc-500'
  return 'bg-amber-400'
}

export interface KpiTargetTableProps {
  targets: UnifiedKpiTarget[]
  role: KpiTargetRole
  onView?: (target: UnifiedKpiTarget) => void
  onEdit?: (target: UnifiedKpiTarget) => void
  onDelete?: (target: UnifiedKpiTarget) => void
  emptyTitle?: string
  emptyMessage?: string
}

/**
 * The single KPI register table used by the Admin, HR and Department Head
 * surfaces. Action buttons are derived from role capabilities, so a
 * Department Head can never render edit/delete controls and an Employee is
 * never given management actions on an officially assigned target.
 */
export function KpiTargetTable({
  targets,
  role,
  onView,
  onEdit,
  onDelete,
  emptyTitle = 'No KPI targets in this view',
  emptyMessage = 'Adjust the filters to widen the register.',
}: KpiTargetTableProps) {
  const capabilities = kpiTargetCapabilities(role)
  const canView = capabilities.view && Boolean(onView)
  const canEdit = capabilities.edit && Boolean(onEdit)
  const canDelete = capabilities.delete && Boolean(onDelete)
  const showActions = canView || canEdit || canDelete

  if (targets.length === 0) {
    return <EmptyState title={emptyTitle} message={emptyMessage} />
  }

  return (
    <Table>
      <thead>
        <tr>
          <Th>KPI</Th>
          <Th>Employee</Th>
          <Th>Department</Th>
          <Th>Target period</Th>
          <Th className="text-right">Target</Th>
          <Th className="text-right">Actual</Th>
          <Th className="text-right">Achievement</Th>
          <Th className="text-right">Tasks</Th>
          <Th>Status</Th>
          <Th>Period end</Th>
          {showActions ? <Th className="text-right">Actions</Th> : null}
        </tr>
      </thead>
      <tbody>
        {targets.map((target) => (
          <tr key={target.id} className="border-b border-slate-100 last:border-0">
            <Td>
              <p className="font-medium text-slate-800">{target.title}</p>
              {target.description ? (
                <p className="max-w-xs truncate text-[11px] text-slate-400">{target.description}</p>
              ) : null}
            </Td>
            <Td>
              <p className="font-semibold text-slate-700">{target.employeeName ?? '—'}</p>
              {target.employeeNumber ? (
                <p className="text-[11px] text-slate-400">{target.employeeNumber}</p>
              ) : null}
            </Td>
            <Td className="text-slate-500">{target.departmentName ?? '—'}</Td>
            <Td className="text-xs text-slate-500">{target.period ?? '—'}</Td>
            <Td className="text-right tabular-nums">
              {targetValue(target.targetValue, target.targetUnit)}
            </Td>
            <Td className="text-right tabular-nums">
              {target.actualValue === null ? (
                <span className="text-slate-400" title="No linked task data">
                  &mdash;
                </span>
              ) : (
                num(target.actualValue)
              )}
            </Td>
            <Td className="text-right tabular-nums">
              {progressBar(target.progressPct)}
              {target.tasksTotal > 0 ? (
                <p className="pt-1 text-[10px] font-normal text-slate-400">
                  {target.tasksCompleted}/{target.tasksTotal} tasks
                </p>
              ) : null}
            </Td>
            <Td className="text-right tabular-nums">{num(target.tasksTotal)}</Td>
            <Td>
              <StatusBadge status={target.status} />
              {target.storedStatus && target.storedStatus !== target.status ? (
                <p className="mt-1 text-[10px] text-slate-400">stored: {target.storedStatus}</p>
              ) : null}
            </Td>
            <Td className="text-xs text-slate-500">{shortDate(target.endDate)}</Td>
            {showActions ? (
              <Td className="text-right">
                <div className="flex justify-end gap-1">
                  {canView && onView ? (
                    <button
                      type="button"
                      onClick={() => onView(target)}
                      className="rounded-md px-2 py-1 text-xs font-bold text-slate-600 hover:bg-slate-100"
                    >
                      View
                    </button>
                  ) : null}
                  {canEdit && onEdit ? (
                    <button
                      type="button"
                      onClick={() => onEdit(target)}
                      className="rounded-md px-2 py-1 text-xs font-bold text-jpc-700 hover:bg-jpc-50"
                    >
                      Edit
                    </button>
                  ) : null}
                  {canDelete && onDelete ? (
                    <button
                      type="button"
                      onClick={() => onDelete(target)}
                      className="rounded-md px-2 py-1 text-xs font-bold text-rose-600 hover:bg-rose-50"
                    >
                      Delete
                    </button>
                  ) : null}
                </div>
              </Td>
            ) : null}
          </tr>
        ))}
      </tbody>
    </Table>
  )
}

/** Shared detail layout for the Admin, HR and Department Head target modals. */
export function KpiTargetDetails({ target }: { target: UnifiedKpiTarget }) {
  const rows: Array<{ label: string; value: string }> = [
    { label: 'KPI title', value: target.title },
    { label: 'Description', value: target.description ?? '—' },
    { label: 'Employee', value: target.employeeName ?? '—' },
    { label: 'Employee number', value: target.employeeNumber ?? '—' },
    { label: 'Department', value: target.departmentName ?? '—' },
    { label: 'Academic year', value: target.academicYearName ?? target.period ?? '—' },
    { label: 'Target', value: targetValue(target.targetValue, target.targetUnit) },
    {
      label: 'Actual',
      value: target.actualValue === null ? '— (no linked task data)' : num(target.actualValue),
    },
    { label: 'Achievement', value: pct(target.progressPct) },
    {
      label: 'Linked tasks',
      value: `${num(target.tasksCompleted)} of ${num(target.tasksTotal)} completed`,
    },
    { label: 'Start date', value: shortDate(target.startDate) },
    { label: 'Due date', value: shortDate(target.endDate) },
  ]

  return (
    <div className="space-y-4">
      <div className="flex flex-wrap items-center gap-2">
        <StatusBadge status={target.status} />
        {target.storedStatus && target.storedStatus !== target.status ? (
          <span className="text-xs text-slate-500">Stored status: {target.storedStatus}</span>
        ) : null}
      </div>
      <dl className="divide-y divide-slate-100">
        {rows.map((row) => (
          <div key={row.label} className="grid grid-cols-1 gap-1 py-2.5 sm:grid-cols-3">
            <dt className="text-[11px] font-bold uppercase tracking-wider text-slate-500">{row.label}</dt>
            <dd className="break-words text-sm text-slate-800 sm:col-span-2">{row.value}</dd>
          </div>
        ))}
      </dl>
    </div>
  )
}
