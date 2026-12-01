import { render, screen, waitFor } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { MemoryRouter } from 'react-router-dom'
import { afterEach, describe, expect, it, vi } from 'vitest'
import { AuthContext, type AuthContextValue } from '../../auth/useAuth'
import { EmployeeReportPage } from './EmployeeReportPage'

function json(data: unknown, status = 200) {
  return {
    ok: status >= 200 && status < 300,
    status,
    json: async () => ({ success: status < 400, message: 'ok', data }),
    headers: { get: () => null },
  } as unknown as Response
}

const options = {
  departments: [{ id: 1, name: 'College of Education' }],
  positions: [],
  academic_years: [],
  years: [],
  months: [],
  report_statuses: [],
  task_statuses: [],
  employment_statuses: [],
  account_statuses: [],
}

const employeeRows = [
  {
    rank: 1,
    employee_id: 9,
    employee_number: 'EMP-009',
    employee_name: 'Ana Santos',
    department_id: 1,
    department_name: 'College of Education',
    total_tasks: 4,
    completed_tasks: 3,
    pending_tasks: 1,
    overdue_tasks: 0,
    on_time: 2,
    late: 1,
    completion_rate: 75,
    approval_rate: 50,
    on_time_rate: 50,
    productivity_score: 88,
    rating: 'Very Good',
  },
]

const employeeReport = {
  report_type: 'employee_progress',
  period: 'November 2026',
  period_key: { type: 'monthly', year: 2026, month: 11 },
  scope: 'employee',
  employee_id: 9,
  source: 'computed',
  has_data: true,
  generated_at: '2026-11-25T00:00:00+00:00',
  calculation_version: 'v1.0',
  employee: {
    id: 9,
    name: 'Ana Santos',
    employee_number: 'EMP-009',
    department: 'College of Education',
    position: 'Faculty Member',
  },
  metrics: {
    tasks_assigned: 4,
    tasks_completed: 3,
    task_completion_rate: 75,
    reports_expected: 2,
    reports_submitted: 2,
    report_completion_rate: 100,
    on_time_submission_rate: 50,
    approval_rate: 50,
    target_achievement_rate: null,
    targets_total: 0,
    targets_achieved: 0,
    productivity_score: 88,
    rating: 'Very Good',
  },
}

function authValue(role: string, employeeId: number | null): AuthContextValue {
  return {
    user: {
      id: role === 'employee' ? 9 : 1,
      name: role === 'employee' ? 'Ana Santos' : 'JPC Admin',
      email: 'user@jpc.local',
      status: 'active',
      role,
      employee_id: employeeId,
      permissions: ['reports.view', 'analytics.view'],
      last_login_at: null,
    },
    loading: false,
    error: null,
    login: vi.fn(),
    logout: vi.fn(),
    clearError: vi.fn(),
  }
}

function stubApi() {
  const fetchMock = vi.fn((input: RequestInfo | URL) => {
    const url = String(input)
    if (url.includes('/reports/options')) return Promise.resolve(json(options))
    if (url.includes('/reports/employees')) return Promise.resolve(json(employeeRows))
    if (url.includes('/reports/employee?')) return Promise.resolve(json(employeeReport))
    return Promise.resolve(json(null))
  })
  vi.stubGlobal('fetch', fetchMock)
  return fetchMock
}

function renderPage(role = 'admin', employeeId: number | null = null) {
  return render(
    <MemoryRouter>
      <AuthContext.Provider value={authValue(role, employeeId)}>
        <EmployeeReportPage />
      </AuthContext.Provider>
    </MemoryRouter>,
  )
}

afterEach(() => {
  vi.unstubAllGlobals()
  vi.clearAllMocks()
})

describe('EmployeeReportPage', () => {
  it('does not call the employee report endpoint before a manager picks an employee', async () => {
    const fetchMock = stubApi()
    renderPage()

    expect(await screen.findByText('Employee progress report')).toBeInTheDocument()
    // The employee selector is deliberately empty on first load.
    expect(screen.getByRole('combobox', { name: 'Employee' })).toHaveValue('')
    await waitFor(() => {
      const urls = fetchMock.mock.calls.map(([input]) => String(input))
      expect(urls.some((url) => url.includes('/reports/employee?'))).toBe(false)
    })
  })

  it('loads the selected employee report with a real employee id', async () => {
    const fetchMock = stubApi()
    const user = userEvent.setup()
    renderPage()

    await screen.findByRole('option', { name: 'Ana Santos' })
    await user.selectOptions(screen.getByRole('combobox', { name: 'Employee' }), '9')

    await waitFor(() => {
      const urls = fetchMock.mock.calls.map(([input]) => String(input))
      expect(urls.some((url) => url.includes('/reports/employee?') && url.includes('employee_id=9'))).toBe(true)
    })
  })

  it('loads the signed-in employee report without a manager selector', async () => {
    const fetchMock = stubApi()
    renderPage('employee', 9)

    await waitFor(() => {
      const urls = fetchMock.mock.calls.map(([input]) => String(input))
      expect(urls.some((url) => url.includes('/reports/employee?') && url.includes('employee_id=9'))).toBe(true)
    })

    // Manager-only metadata endpoints are analytics-scoped and would 403.
    const urls = fetchMock.mock.calls.map(([input]) => String(input))
    expect(urls.some((url) => url.includes('/reports/options'))).toBe(false)
    expect(urls.some((url) => url.includes('/reports/employees'))).toBe(false)
  })
})
