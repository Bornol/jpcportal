import { render, screen } from '@testing-library/react'
import { describe, expect, it, vi } from 'vitest'
import {
  KpiTargetTable,
  kpiTargetCapabilities,
  normaliseAdminKpiTarget,
  normaliseEmployeeTarget,
  normaliseHrTarget,
} from './KpiTargetRegister'
import type { KpiTargetItem } from '../../services/adminDashboardService'
import type { HrTargetItem } from '../../services/targetService'
import type { EmployeeTargetItem } from '../../services/employeePortalService'

const adminTarget: KpiTargetItem = {
  id: 41,
  annual_plan_id: 7,
  academic_year_id: 3,
  academic_year_name: '2026-2027',
  employee_id: 19,
  employee_name: 'Maria Santos',
  employee_number: 'EMP-019',
  department_id: 2,
  department_name: 'College of Education',
  kpi: 'Submit monthly faculty reports',
  description: 'Reports are due on the last working day.',
  target: 12,
  target_unit: 'reports',
  actual: null,
  tasks_total: 0,
  tasks_completed: 0,
  achievement_pct: null,
  stored_status: 'active',
  derived_status: 'not_started',
  period: '2026-2027',
  start_date: '2026-06-01',
  end_date: '2027-05-31',
}

const hrTarget: HrTargetItem = {
  id: 41,
  annual_plan_id: 7,
  employee_id: 19,
  employee_name: 'Maria Santos',
  employee_number: 'EMP-019',
  department_id: 2,
  department_name: 'College of Education',
  kpi: 'Submit monthly faculty reports',
  description: 'Reports are due on the last working day.',
  target: 12,
  target_unit: 'reports',
  actual: 3,
  tasks_total: 4,
  tasks_completed: 3,
  achievement_pct: 75,
  stored_status: 'active',
  derived_status: 'in_progress',
  period: '2026-2027',
  start_date: '2026-06-01',
  end_date: '2027-05-31',
}

const employeeTarget: EmployeeTargetItem = {
  id: 41,
  title: 'Submit monthly faculty reports',
  description: 'Reports are due on the last working day.',
  assigned_employee: 'Maria Santos',
  employee_number: 'EMP-019',
  assigned_department: 'College of Education',
  metric: 'reports',
  target_value: 12,
  actual_value: 3,
  target_unit: 'reports',
  progress: 75,
  completion_percentage: 75,
  remaining_target: 9,
  target_period: '2026-2027',
  status: 'in_progress',
  derived_status: 'in_progress',
  progress_source: 'tasks',
  start_date: '2026-06-01',
  end_date: '2027-05-31',
  breakdowns_count: 0,
  breakdowns_completed: 0,
  milestones_count: 0,
  milestones_achieved: 0,
  tasks_total: 4,
  tasks_completed: 3,
  notes_count: 0,
  pending_adjustments: 0,
}

describe('KPI target capabilities', () => {
  it('gives Admin and HR full management while protecting official records from Department Heads and Employees', () => {
    expect(kpiTargetCapabilities('admin')).toMatchObject({
      view: true,
      create: true,
      edit: true,
      delete: true,
      manageEmployeeTasks: true,
      reviewReports: true,
    })
    expect(kpiTargetCapabilities('hr')).toMatchObject({
      view: true,
      create: true,
      edit: true,
      delete: true,
    })
    expect(kpiTargetCapabilities('department_head')).toMatchObject({
      view: true,
      create: false,
      edit: false,
      delete: false,
      manageEmployeeTasks: true,
      reviewReports: true,
    })
    expect(kpiTargetCapabilities('employee')).toMatchObject({
      view: true,
      create: false,
      edit: false,
      delete: false,
      manageEmployeeTasks: false,
      manageOwnProgress: true,
    })
  })
})

describe('KPI target normalizers', () => {
  it('normalises the shared Admin/Department Head row without inventing progress', () => {
    const view = normaliseAdminKpiTarget(adminTarget)

    expect(view).toMatchObject({
      id: 41,
      title: 'Submit monthly faculty reports',
      employeeId: 19,
      departmentId: 2,
      academicYearName: '2026-2027',
      targetValue: 12,
      actualValue: null,
      progressPct: null,
      progressSource: null,
      tasksTotal: 0,
      source: 'admin',
    })
  })

  it('normalises the HR row into the same view model', () => {
    const view = normaliseHrTarget(hrTarget)

    expect(view).toMatchObject({
      id: 41,
      title: 'Submit monthly faculty reports',
      employeeName: 'Maria Santos',
      departmentName: 'College of Education',
      actualValue: 3,
      progressPct: 75,
      progressSource: 'tasks',
      tasksCompleted: 3,
      tasksTotal: 4,
      source: 'hr',
    })
  })

  it('normalises the Employee workspace row and keeps no-data progress null', () => {
    const view = normaliseEmployeeTarget(employeeTarget)
    expect(view).toMatchObject({
      id: 41,
      title: 'Submit monthly faculty reports',
      targetValue: 12,
      actualValue: 3,
      progressPct: 75,
      progressSource: 'tasks',
      status: 'in_progress',
      source: 'employee',
    })

    const withoutEvidence = normaliseEmployeeTarget({
      ...employeeTarget,
      progress: null,
      completion_percentage: null,
      actual_value: 0,
    })
    expect(withoutEvidence.actualValue).toBeNull()
    expect(withoutEvidence.progressPct).toBeNull()
  })
})

describe('KpiTargetTable action visibility', () => {
  const onView = vi.fn()
  const onEdit = vi.fn()
  const onDelete = vi.fn()

  it('shows management actions to Admin', () => {
    render(
      <KpiTargetTable
        targets={[normaliseAdminKpiTarget(adminTarget)]}
        role="admin"
        onView={onView}
        onEdit={onEdit}
        onDelete={onDelete}
      />,
    )

    expect(screen.getByRole('button', { name: 'View' })).toBeInTheDocument()
    expect(screen.getByRole('button', { name: 'Edit' })).toBeInTheDocument()
    expect(screen.getByRole('button', { name: 'Delete' })).toBeInTheDocument()
  })

  it('never renders edit or delete for Department Heads or Employees', () => {
    const { rerender } = render(
      <KpiTargetTable
        targets={[normaliseAdminKpiTarget(adminTarget)]}
        role="department_head"
        onView={onView}
        onEdit={onEdit}
        onDelete={onDelete}
      />,
    )

    expect(screen.getByRole('button', { name: 'View' })).toBeInTheDocument()
    expect(screen.queryByRole('button', { name: 'Edit' })).not.toBeInTheDocument()
    expect(screen.queryByRole('button', { name: 'Delete' })).not.toBeInTheDocument()

    rerender(
      <KpiTargetTable
        targets={[normaliseEmployeeTarget(employeeTarget)]}
        role="employee"
        onView={onView}
        onEdit={onEdit}
        onDelete={onDelete}
      />,
    )

    expect(screen.getByRole('button', { name: 'View' })).toBeInTheDocument()
    expect(screen.queryByRole('button', { name: 'Edit' })).not.toBeInTheDocument()
    expect(screen.queryByRole('button', { name: 'Delete' })).not.toBeInTheDocument()
  })

  it('renders no action column when no role action is supplied', () => {
    render(<KpiTargetTable targets={[normaliseEmployeeTarget(employeeTarget)]} role="employee" />)

    expect(screen.queryByRole('button', { name: 'View' })).not.toBeInTheDocument()
    expect(screen.queryByRole('button', { name: 'Edit' })).not.toBeInTheDocument()
    expect(screen.queryByRole('button', { name: 'Delete' })).not.toBeInTheDocument()
  })

  it('renders the no-data achievement marker instead of 0%', () => {
    render(
      <KpiTargetTable targets={[normaliseAdminKpiTarget(adminTarget)]} role="department_head" onView={onView} />,
    )

    expect(screen.getAllByText('—').length).toBeGreaterThanOrEqual(2)
    expect(screen.queryByText('0%')).not.toBeInTheDocument()
  })
})
