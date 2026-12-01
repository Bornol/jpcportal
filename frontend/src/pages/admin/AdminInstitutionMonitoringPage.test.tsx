import { render, screen, waitFor } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { MemoryRouter } from 'react-router-dom'
import { afterEach, describe, expect, it, vi } from 'vitest'
import AdminInstitutionMonitoringPage from './AdminInstitutionMonitoringPage'
import type { MonitoringOptions } from '../../services/adminDashboardService'
import type { AdminReportItem } from '../../services/adminPortalService'
import type { InstitutionReport } from '../../types/reporting'

function json<T>(data: T, status = 200): Response {
  return {
    ok: status >= 200 && status < 300,
    status,
    json: async () => ({ success: status < 400, message: 'ok', data }),
    headers: { get: () => null },
  } as unknown as Response
}

const options: MonitoringOptions = {
  institution: { name: 'John Paul College', system_name: 'JPC Portal' },
  academic_years: [],
  departments: [{ id: 3, name: 'Criminal Justice' }],
  employees: [],
  task_statuses: [],
  report_statuses: [{ value: 'approved', label: 'Approved' }],
}

const institutionReport: InstitutionReport = {
  report_type: 'institution_performance',
  period: '2026-11-01 – 2026-11-30',
  period_key: { type: 'custom', from: '2026-11-01', to: '2026-11-30' },
  scope: 'institution',
  department_id: null,
  source: 'computed',
  summary: {
    total_employees: 42,
    active_employees: 40,
    total_departments: 8,
    tasks_assigned: 120,
    tasks_completed: 84,
    task_completion_rate: 70,
    reports_expected: 120,
    reports_submitted: 96,
    late_reports: 4,
    late_submitted: 3,
    late_outstanding: 1,
    pending_reports: 7,
    awaiting_action: 7,
    awaiting_submission: 24,
    approval_rate: 75,
    target_achievement_rate: 68,
    average_productivity: 72,
    on_time_rate: 88,
    data_quality_score: null,
    data_quality_records_checked: 0,
    data_quality_issues_found: 0,
  },
  calculation_version: 'v1.0',
  data_sources: ['tasks', 'reports'],
  has_data: true,
  generated_at: '2026-11-25T00:00:00+00:00',
}

const adminReports: AdminReportItem[] = [
  {
    id: 11,
    title: 'Annual Departmental Report',
    version: 1,
    status: 'approved',
    ai_status: 'completed',
    task_title: 'Prepare Annual Departmental Report',
    employee_name: 'JV Bantugan',
    employee_number: 'EMP-010',
    department_name: 'Criminal Justice',
    submitted_at: '2026-11-20T04:43:36+00:00',
    deadline: '2026-11-30',
    is_late: false,
  },
]

function stubFetch() {
  const fetchMock = vi.fn(async (input: string | URL | Request) => {
    const url = String(input)
    if (url.includes('/admin/monitoring-options')) return json(options)
    if (url.includes('/reports/institution')) return json(institutionReport)
    if (url.includes('/admin/reports')) return json(adminReports)
    return json(null, 404)
  })
  vi.stubGlobal('fetch', fetchMock)
  return fetchMock
}

afterEach(() => {
  vi.unstubAllGlobals()
  vi.clearAllMocks()
})

describe('AdminInstitutionMonitoringPage', () => {
  it('renders only institution-scoped monitoring content', async () => {
    const fetchMock = stubFetch()

    render(
      <MemoryRouter>
        <AdminInstitutionMonitoringPage />
      </MemoryRouter>,
    )

    expect(await screen.findByRole('heading', { name: 'Institution Report Monitoring' })).toBeInTheDocument()
    expect(screen.getByText('Total Institutions')).toBeInTheDocument()
    expect(screen.getByText('Institution Reports')).toBeInTheDocument()
    expect(screen.getByText('Institution Performance')).toBeInTheDocument()
    expect(screen.getByText('Total Departments')).toBeInTheDocument()
    expect(
      screen.getByRole('option', { name: 'John Paul College' }),
    ).toBeInTheDocument()
    expect(screen.getByRole('heading', { name: 'Institution Report Register' })).toBeInTheDocument()
    expect(screen.getByRole('heading', { name: 'Department Report Status' })).toBeInTheDocument()
    expect(screen.getByRole('heading', { name: 'Institution Performance Analytics' })).toBeInTheDocument()
    expect(screen.getByText('Institution Comparison Chart')).toBeInTheDocument()
    expect(screen.getByText('Institution Report Statistics')).toBeInTheDocument()

    expect(screen.queryByRole('heading', { name: 'Report Monitoring Chart' })).not.toBeInTheDocument()
    expect(screen.queryByRole('heading', { name: 'Task Completion Chart' })).not.toBeInTheDocument()

    const urls = fetchMock.mock.calls.map(([input]) => String(input))
    expect(urls.some((url) => url.includes('/admin/report-monitoring'))).toBe(false)
    expect(urls.some((url) => url.includes('/admin/task-monitoring'))).toBe(false)
  })

  it('applies the department filter to institution and register endpoints', async () => {
    const fetchMock = stubFetch()
    const user = userEvent.setup()

    render(
      <MemoryRouter>
        <AdminInstitutionMonitoringPage />
      </MemoryRouter>,
    )

    await screen.findAllByText('Annual Departmental Report')
    await user.selectOptions(screen.getByLabelText('Department'), '3')

    await waitFor(() => {
      const urls = fetchMock.mock.calls.map(([input]) => String(input))
      expect(urls.some((url) => url.includes('/reports/institution?') && url.includes('department_id=3'))).toBe(true)
      expect(urls.some((url) => url.includes('/admin/reports?') && url.includes('department_id=3'))).toBe(true)
    })
  })
})
