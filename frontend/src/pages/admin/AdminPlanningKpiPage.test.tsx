import { render, screen, waitFor, within } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { afterEach, describe, expect, it, vi } from 'vitest'
import AdminPlanningKpiPage from './AdminPlanningKpiPage'

function json(payload: unknown, status = 200) {
  return {
    ok: status >= 200 && status < 300,
    status,
    json: async () => payload,
  }
}

const PLANNING = {
  success: true,
  message: 'Planning overview loaded successfully.',
  data: {
    summary: {
      academic_years: 1,
      annual_plans: 1,
      annual_plans_by_status: { approved: 1 },
      department_plans: 1,
      employee_targets: 1,
      employee_targets_by_status: { active: 1 },
    },
    academic_years: [
      {
        id: 1,
        name: '2026-2027',
        start_date: '2026-06-01T00:00:00.000000Z',
        end_date: '2027-05-31T00:00:00.000000Z',
        status: 'active',
      },
    ],
    annual_plans: [
      {
        id: 10,
        academic_year_id: 1,
        department_id: 7,
        title: 'Faculty Performance and Academic Reporting Plan',
        description: 'Development plan for teacher education faculty.',
        status: 'approved',
        approved_at: '2026-06-01T00:00:00.000000Z',
        department_plans_count: 1,
        employee_targets_count: 1,
        department: { id: 7, name: 'Teacher Education' },
        academic_year: { id: 1, name: '2026-2027' },
      },
    ],
    department_plans: [
      {
        id: 20,
        annual_plan_id: 10,
        department_id: 7,
        title: 'Departmental Reporting and Compliance Plan',
        status: 'approved',
        approved_at: '2026-06-02T00:00:00.000000Z',
        department: { id: 7, name: 'Teacher Education' },
        annual_plan: { id: 10, title: 'Faculty Performance and Academic Reporting Plan' },
      },
    ],
    employee_targets: [
      {
        id: 30,
        annual_plan_id: 10,
        employee_id: 3,
        title: 'Submit quarterly progress reports',
        target_value: '12.00',
        target_unit: 'reports',
        start_date: '2026-06-01T00:00:00.000000Z',
        end_date: '2027-05-31T00:00:00.000000Z',
        status: 'active',
        tasks_count: 1,
        employee_name: 'Maria Santos',
        employee_number: 'EMP-001',
        department_name: 'Teacher Education',
      },
    ],
  },
}

const HR_TARGETS = {
  success: true,
  message: 'Targets loaded.',
  data: {
    summary: {
      total_kpis: 1,
      completed_targets: 0,
      in_progress_targets: 1,
      missed_targets: 0,
      not_started_targets: 0,
      avg_kpi_achievement: 50,
    },
    items: [
      {
        id: 30,
        annual_plan_id: 10,
        employee_id: 3,
        employee_name: 'Maria Santos',
        employee_number: 'EMP-001',
        department_id: 7,
        department_name: 'Teacher Education',
        kpi: 'Submit quarterly progress reports',
        description: null,
        target: 12,
        target_unit: 'reports',
        actual: 6,
        tasks_total: 12,
        tasks_completed: 6,
        achievement_pct: 50,
        stored_status: 'active',
        derived_status: 'in_progress',
        period: '2026-2027',
        start_date: '2026-06-01',
        end_date: '2027-05-31',
      },
    ],
    meta: { current_page: 1, last_page: 1, per_page: 15, total: 1, from: 1, to: 1 },
    options: {
      departments: [{ id: 7, name: 'Teacher Education' }],
      academic_years: [{ id: 1, name: '2026-2027', status: 'active' }],
      statuses: [{ value: 'in_progress', label: 'In Progress' }],
      stored_statuses: [{ value: 'active', label: 'Active' }],
      employees: [],
      annual_plans: [],
    },
  },
}

const KPI = {
  success: true,
  message: 'KPI targets loaded.',
  data: {
    items: [
      {
        id: 1,
        annual_plan_id: 10,
        academic_year_id: 1,
        academic_year_name: '2026-2027',
        employee_id: 3,
        employee_name: 'Maria Santos',
        employee_number: 'EMP-001',
        department_id: 7,
        department_name: 'Teacher Education',
        kpi: 'Submit monthly faculty reports',
        description: null,
        target: 12,
        target_unit: 'reports',
        actual: 6,
        tasks_total: 12,
        tasks_completed: 6,
        achievement_pct: 50,
        stored_status: 'active',
        derived_status: 'in_progress',
        period: '2026-2027',
        start_date: '2026-06-01',
        end_date: '2027-05-31',
      },
    ],
    meta: { current_page: 1, last_page: 1, per_page: 15, total: 1 },
    summary: {
      total_kpis: 1,
      completed_targets: 0,
      in_progress_targets: 1,
      missed_targets: 0,
      not_started_targets: 0,
      avg_kpi_achievement: 50,
    },
    options: {
      departments: [{ id: 7, name: 'Teacher Education' }],
      academic_years: [{ id: 1, name: '2026-2027', status: 'active' }],
      department_heads: [],
      statuses: [{ value: 'in_progress', label: 'In Progress' }],
    },
  },
}

function stubApi() {
  const fetchMock = vi.fn((input: RequestInfo | URL) => {
    const url = String(input)
    if (url.includes('/admin/kpi-targets')) return Promise.resolve(json(KPI))
    if (url.includes('/hr/targets')) return Promise.resolve(json(HR_TARGETS))
    if (url.includes('/planning')) return Promise.resolve(json(PLANNING))
    return Promise.resolve(json({ success: false, message: 'Not found.' }, 404))
  })
  vi.stubGlobal('fetch', fetchMock)
  return fetchMock
}

describe('AdminPlanningKpiPage', () => {
  afterEach(() => {
    vi.unstubAllGlobals()
  })

  it('renders summary cards and every planning tab from the existing data', async () => {
    stubApi()
    render(<AdminPlanningKpiPage />)

    expect(await screen.findByRole('heading', { level: 1, name: 'Planning & KPI Targets' })).toBeInTheDocument()

    // Summary cards.
    expect(screen.getAllByText('Academic years').length).toBeGreaterThan(0)
    expect(screen.getAllByText('Annual plans').length).toBeGreaterThan(0)
    expect(screen.getAllByText('Department plans').length).toBeGreaterThan(0)
    expect(screen.getAllByText('Employee targets').length).toBeGreaterThan(0)

    // Academic years is the default tab, with search/status/sort controls.
    expect(await screen.findByText('2026-2027')).toBeInTheDocument()
    expect(screen.getByText('All statuses')).toBeInTheDocument()
    expect(screen.getByText('Most recent start date')).toBeInTheDocument()

    const user = userEvent.setup()
    await user.click(screen.getByRole('tab', { name: 'Annual Plans' }))
    expect(screen.getByText('Faculty Performance and Academic Reporting Plan')).toBeInTheDocument()

    await user.click(screen.getByRole('tab', { name: 'Department Plans' }))
    expect(screen.getByText('Departmental Reporting and Compliance Plan')).toBeInTheDocument()

    await user.click(screen.getByRole('tab', { name: 'Employee Targets' }))
    expect(screen.getAllByText('Submit quarterly progress reports').length).toBeGreaterThan(0)
    expect(screen.getAllByText('Maria Santos').length).toBeGreaterThan(0)
    // The existing HR management surface is embedded in this tab.
    expect(await screen.findByRole('button', { name: 'New target' })).toBeInTheDocument()
  })

  it('filters the active tab with the search box', async () => {
    stubApi()
    render(<AdminPlanningKpiPage />)

    await screen.findByText('2026-2027')
    const user = userEvent.setup()
    await user.click(screen.getByRole('tab', { name: 'Annual Plans' }))

    await user.type(screen.getByPlaceholderText('Search plans, year or department…'), 'no such plan')

    expect(screen.getByText('No annual plans match')).toBeInTheDocument()
  })

  it('embeds the existing KPI register with its management controls', async () => {
    stubApi()
    render(<AdminPlanningKpiPage />)

    await screen.findByText('2026-2027')
    const user = userEvent.setup()
    await user.click(screen.getByRole('tab', { name: 'KPI Targets' }))

    await waitFor(() => expect(screen.getByText('Submit monthly faculty reports')).toBeInTheDocument())
    expect(screen.getByRole('button', { name: '+ Create KPI Target' })).toBeInTheDocument()
    expect(screen.getByText('Total KPIs')).toBeInTheDocument()
  })

  it('can open directly on the KPI tab', async () => {
    stubApi()
    render(<AdminPlanningKpiPage defaultTab="kpi" />)

    expect(await screen.findByRole('heading', { level: 1, name: 'Planning & KPI Targets' })).toBeInTheDocument()
    expect(await screen.findByText('Submit monthly faculty reports')).toBeInTheDocument()
    expect(screen.getByRole('tab', { name: 'KPI Targets' })).toHaveAttribute('aria-selected', 'true')
  })

  it('shows an error panel when the planning overview fails', async () => {
    vi.stubGlobal(
      'fetch',
      vi.fn(() => Promise.resolve(json({ success: false, message: 'Server exploded.' }, 500))),
    )

    render(<AdminPlanningKpiPage />)
    expect(await screen.findByText('Server exploded.')).toBeInTheDocument()
    expect(within(document.body).getByRole('button', { name: 'Try again' })).toBeInTheDocument()
  })

  it('keeps the target Search button beside the search input and applies it', async () => {
    const fetchMock = stubApi()
    render(<AdminPlanningKpiPage defaultTab="employee" />)

    await screen.findByRole('button', { name: 'New target' })
    const input = screen.getByPlaceholderText('Title or description…')
    const button = screen.getByRole('button', { name: 'Search' })

    expect(input.closest('label')?.parentElement).toBe(button.parentElement)
    expect(button.previousElementSibling).toBe(input.closest('label'))

    const user = userEvent.setup()
    await user.type(input, 'no such target')
    await user.click(button)

    await waitFor(() =>
      expect(
        fetchMock.mock.calls.some(([request]) => {
          const url = String(request)
          return url.includes('/hr/targets?') && url.includes('search=no+such+target')
        }),
      ).toBe(true),
    )
  })
})
