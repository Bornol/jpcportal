import { render, screen, waitFor, within } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { MemoryRouter } from 'react-router-dom'
import { afterEach, describe, expect, it, vi } from 'vitest'
import AdminReportMonitoringPage from './AdminReportMonitoringPage'
import type {
  MonitoringOptions,
  ReportAiValidationData,
  ReportMonitoringData,
} from '../../services/adminDashboardService'

function json<T>(data: T, status = 200, message = 'ok'): Response {
  return {
    ok: status >= 200 && status < 300,
    status,
    json: async () => ({ success: status < 400, message, data }),
    headers: { get: () => null },
  } as unknown as Response
}

const monitoring: ReportMonitoringData = {
  items: [
    {
      id: 1,
      title: 'Live Validated Report',
      employee: 'JV Bantugan',
      employee_id: 10,
      employee_number: 'EMP-010',
      department: 'Criminal Justice',
      task: 'Prepare Annual Departmental Report',
      task_id: 36,
      submission_date: '2026-11-20',
      submitted_at: '2026-11-20T04:43:36+00:00',
      due_date: '2026-11-30',
      status: 'approved',
      status_label: 'Approved',
      is_late: false,
      ai_status: 'completed',
      ai_validation_score: 82.4,
      ai_result: 'warning',
      ai_validation_available: true,
      ai_validation_provenance: 'ai_generated',
      ai_validation_message: null,
      ai_validation_provider: 'groq',
      ai_validation_model: 'openai/gpt-oss-120b',
      ai_validation_generated_at: '2026-11-24T13:46:40+00:00',
      ai_validation_history_count: 2,
      approvals_count: 1,
      approval_status: 'approved',
    },
    {
      id: 2,
      title: 'Seeded Sample Report',
      employee: 'Maria Santos',
      employee_id: 11,
      employee_number: 'EMP-011',
      department: 'Academic Affairs',
      task: 'Submit Monthly Accomplishment Report',
      task_id: 37,
      submission_date: '2026-11-19',
      submitted_at: '2026-11-19T04:43:36+00:00',
      due_date: '2026-11-30',
      status: 'submitted',
      status_label: 'Submitted',
      is_late: false,
      ai_status: 'completed',
      ai_validation_score: null,
      ai_result: null,
      ai_validation_available: false,
      ai_validation_provenance: 'sample_excluded',
      ai_validation_message: 'AI Validation Unavailable',
      ai_validation_provider: null,
      ai_validation_model: null,
      ai_validation_generated_at: null,
      ai_validation_history_count: 1,
      approvals_count: 0,
      approval_status: 'submitted',
    },
  ],
  meta: { current_page: 1, last_page: 1, per_page: 15, total: 2 },
  summary: { total: 2, approved: 1, pending: 1, returned: 0, revision_required: 0, submitted: 1, under_review: 0, late: 0 },
}

const options: MonitoringOptions = {
  institution: { name: 'John Paul College', system_name: 'JPC Portal' },
  academic_years: [],
  departments: [],
  employees: [],
  task_statuses: [],
  report_statuses: [],
}

const genuineValidation: ReportAiValidationData = {
  report_id: 1,
  current: {
    is_available: true,
    provenance: 'ai_generated',
    unavailable_message: null,
    message: null,
    overall_score: 82.4,
    confidence_score: 91.2,
    requirement_match: 'partially_matched',
    result: 'warning',
    explanation: 'The report describes the work but does not attach signed minutes.',
    missing_requirements: ['Signed consultation minutes.'],
    observations: ['Enrollment figures are described in the narrative.'],
    recommendations: ['Attach the signed minutes before final review.'],
    requirements: [],
    provider: 'groq',
    model: 'openai/gpt-oss-120b',
    generated_at: '2026-11-24T13:46:40+00:00',
    advisory_label: 'AI-Assisted Requirement Validation',
    disclaimer: 'Advisory output only.',
  },
  history: [
    {
      id: 5,
      ai_analysis_id: 9,
      provider: 'groq',
      model: 'openai/gpt-oss-120b',
      analysis_version: 'v1.0',
      analysis_status: 'completed',
      generated_at: '2026-11-24T13:46:40+00:00',
      is_sample_data: false,
      provenance: 'ai_generated',
      overall_score: 82.4,
      result: 'warning',
      missing_requirements: [],
      observations: [],
      recommendations: [],
      requirements: [],
    },
  ],
}

const sampleValidation: ReportAiValidationData = {
  report_id: 2,
  current: {
    is_available: false,
    provenance: 'sample_excluded',
    unavailable_message: 'AI Validation Unavailable',
    message: 'AI Validation Unavailable — seeded sample rows are excluded from live results.',
    overall_score: null,
    confidence_score: null,
    requirement_match: null,
    result: null,
    explanation: null,
    missing_requirements: [],
    observations: [],
    recommendations: [],
    requirements: [],
    provider: 'jpc.sample',
    model: 'development-sample',
    generated_at: '2026-11-20T00:00:00+00:00',
    advisory_label: 'AI-Assisted Requirement Validation',
    disclaimer: 'Advisory output only.',
  },
  history: [
    {
      id: 4,
      ai_analysis_id: 8,
      provider: 'jpc.sample',
      model: 'development-sample',
      analysis_version: 'v1.0',
      analysis_status: 'completed',
      generated_at: '2026-11-20T00:00:00+00:00',
      is_sample_data: true,
      provenance: 'sample_excluded',
      overall_score: null,
      result: null,
      missing_requirements: [],
      observations: [],
      recommendations: [],
      requirements: [],
    },
  ],
}

function stubFetch(overrides: Record<string, Response> = {}) {
  const fetchMock = vi.fn(async (input: string | URL | Request, init?: RequestInit) => {
    const url = String(input)
    const key = `${init?.method ?? 'GET'} ${url.replace(/^.*\/api\/v1/, '')}`

    if (overrides[key]) return overrides[key]

    if (url.includes('/admin/monitoring-options')) return json(options)
    if (url.includes('/admin/report-monitoring?')) return json(monitoring)
    if (url.includes('/report-monitoring/1/validation-history')) return json(genuineValidation)
    if (url.includes('/report-monitoring/2/validation-history')) return json(sampleValidation)

    return json(null, 404, 'Unexpected test request')
  })

  vi.stubGlobal('fetch', fetchMock)
  return fetchMock
}

afterEach(() => {
  vi.unstubAllGlobals()
  vi.clearAllMocks()
})

describe('AdminReportMonitoringPage AI validation provenance', () => {
  it('shows only the genuine provider score as AI-generated and excludes seeded scores', async () => {
    stubFetch()

    render(
      <MemoryRouter>
        <AdminReportMonitoringPage />
      </MemoryRouter>,
    )

    expect(await screen.findByText('82.4%')).toBeInTheDocument()
    expect(screen.getByText('Total Reports')).toBeInTheDocument()
    expect(screen.getByText('Approved Reports')).toBeInTheDocument()
    expect(screen.getByText('Pending Reports')).toBeInTheDocument()
    expect(screen.getByText('Returned Reports')).toBeInTheDocument()
    expect(screen.getByRole('heading', { name: 'Report Monitoring Chart' })).toBeInTheDocument()
    expect(screen.getByRole('heading', { name: 'AI Validation Results' })).toBeInTheDocument()
    expect(screen.getByRole('heading', { name: 'Report Register' })).toBeInTheDocument()
    expect(screen.queryByText('Total Tasks')).not.toBeInTheDocument()
    expect(screen.queryByText('Total Institutions')).not.toBeInTheDocument()
    expect(screen.getByText('AI-generated')).toBeInTheDocument()
    expect(screen.getByText('warning')).toBeInTheDocument()
    expect(screen.getByText('AI Validation Unavailable')).toBeInTheDocument()
    expect(screen.getByText('Seeded sample records excluded')).toBeInTheDocument()
    expect(screen.getByText('Seeded sample rows excluded')).toBeInTheDocument()
  })

  it('renders sample history without a score or result', async () => {
    stubFetch()
    const user = userEvent.setup()

    render(
      <MemoryRouter>
        <AdminReportMonitoringPage />
      </MemoryRouter>,
    )

    await screen.findByText('Seeded Sample Report')
    const sampleRow = screen.getByText('Seeded Sample Report').closest('tr')
    expect(sampleRow).not.toBeNull()
    await user.click(within(sampleRow as HTMLElement).getByRole('button', { name: /History/ }))

    expect(await screen.findByText('AI validation details — report #2')).toBeInTheDocument()
    expect(screen.getByText(/seeded sample rows are excluded from live results/)).toBeInTheDocument()
    expect(screen.getByText('Sample excluded')).toBeInTheDocument()
    expect(screen.getByText('jpc.sample / development-sample')).toBeInTheDocument()
    expect(screen.queryByText('Seeded consultation minutes.')).not.toBeInTheDocument()
  })

  it('runs validation with the configured provider and reports a successful score', async () => {
    const fetchMock = stubFetch({
      'POST /admin/report-monitoring/1/validate': json({
        report_id: 1,
        status: 'approved',
        provider: 'groq',
        model: 'openai/gpt-oss-120b',
        executed: true,
        validation: genuineValidation.current,
        history: genuineValidation.history,
      }),
    })
    const user = userEvent.setup()

    render(
      <MemoryRouter>
        <AdminReportMonitoringPage />
      </MemoryRouter>,
    )

    await screen.findByText('Live Validated Report')
    const liveRow = screen.getByText('Live Validated Report').closest('tr')
    expect(liveRow).not.toBeNull()
    await user.click(within(liveRow as HTMLElement).getByRole('button', { name: 'Validate' }))

    expect(await screen.findByRole('status')).toHaveTextContent(
      'AI validation completed using the configured provider.',
    )
    expect(fetchMock).toHaveBeenCalledWith(
      expect.stringContaining('/admin/report-monitoring/1/validate'),
      expect.objectContaining({ method: 'POST' }),
    )
  })

  it('shows the exact unavailable message when validation fails', async () => {
    stubFetch({
      'POST /admin/report-monitoring/1/validate': json(
        { detail: 'upstream unavailable' },
        502,
        'AI Validation Unavailable',
      ),
    })
    const user = userEvent.setup()

    render(
      <MemoryRouter>
        <AdminReportMonitoringPage />
      </MemoryRouter>,
    )

    await screen.findByText('Live Validated Report')
    const liveRow = screen.getByText('Live Validated Report').closest('tr')
    expect(liveRow).not.toBeNull()
    await user.click(within(liveRow as HTMLElement).getByRole('button', { name: 'Validate' }))

    const status = await screen.findByRole('status')
    await waitFor(() => expect(status.textContent).toBe('AI Validation Unavailable'))
    expect(status).not.toHaveTextContent('completed successfully')
  })
})
