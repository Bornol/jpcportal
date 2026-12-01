import { render, screen } from '@testing-library/react'
import { MemoryRouter } from 'react-router-dom'
import { afterEach, describe, expect, it, vi } from 'vitest'
import AdminTaskMonitoringPage from './AdminTaskMonitoringPage'
import type { MonitoringOptions, TaskMonitoringData } from '../../services/adminDashboardService'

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
  departments: [],
  employees: [],
  task_statuses: [],
  report_statuses: [],
}

const taskData: TaskMonitoringData = {
  items: [
    {
      assignment_id: 51,
      task_id: 36,
      task_name: 'Prepare Annual Departmental Report',
      task_code: 'CJS-ANN-01',
      assigned_by: 'Admin',
      assigned_to: 'Maria Santos',
      employee_id: 11,
      employee_number: 'EMP-011',
      department: 'Criminal Justice',
      priority: 'high',
      start_date: '2026-11-01',
      due_date: '2026-12-01',
      progress: 75,
      raw_status: 'in_progress',
      status: 'in_progress',
      days_overdue: 0,
    },
  ],
  meta: { current_page: 1, last_page: 1, per_page: 15, total: 5 },
  summary: { total: 5, completed: 3, in_progress: 1, not_started: 1, overdue: 1 },
}

afterEach(() => {
  vi.unstubAllGlobals()
  vi.clearAllMocks()
})

describe('AdminTaskMonitoringPage', () => {
  it('renders only task-scoped monitoring content', async () => {
    const fetchMock = vi.fn(async (input: string | URL | Request) => {
      const url = String(input)
      if (url.includes('/admin/monitoring-options')) return json(options)
      if (url.includes('/admin/task-monitoring?')) return json(taskData)
      return json(null, 404)
    })
    vi.stubGlobal('fetch', fetchMock)

    render(
      <MemoryRouter>
        <AdminTaskMonitoringPage />
      </MemoryRouter>,
    )

    expect(await screen.findByText('Total Tasks')).toBeInTheDocument()
    expect(screen.getByText('Completed Tasks')).toBeInTheDocument()
    expect(screen.getByText('In Progress Tasks')).toBeInTheDocument()
    expect(screen.getByText('Overdue Tasks')).toBeInTheDocument()
    expect(screen.getByRole('heading', { name: 'Task Completion Chart' })).toBeInTheDocument()
    expect(screen.getByRole('heading', { name: 'Task Progress Table' })).toBeInTheDocument()
    expect(screen.getByRole('heading', { name: 'Employee Task Assignments' })).toBeInTheDocument()
    expect(screen.getByText('Maria Santos')).toBeInTheDocument()

    expect(screen.queryByText('Total Reports')).not.toBeInTheDocument()
    expect(screen.queryByText('Total Institutions')).not.toBeInTheDocument()

    const urls = fetchMock.mock.calls.map(([input]) => String(input))
    expect(urls.some((url) => url.includes('/admin/report-monitoring'))).toBe(false)
    expect(urls.some((url) => url.includes('/reports/institution'))).toBe(false)
  })
})
