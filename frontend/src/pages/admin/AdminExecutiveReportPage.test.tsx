import { render, screen, waitFor } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { afterEach, describe, expect, it, vi } from 'vitest'
import AdminExecutiveReportPage from './AdminExecutiveReportPage'
import type { AdminExecutiveDashboardData } from '../../services/adminPortalService'

function json(payload: unknown, status = 200) {
  return {
    ok: status >= 200 && status < 300,
    status,
    json: async () => payload,
  }
}

function dashboard(overrides: Partial<AdminExecutiveDashboardData['ai_executive_summary']> = {}): AdminExecutiveDashboardData {
  return {
    institution: {
      name: 'John Paul College',
      system_name: 'JPC EPMS',
      academic_year: '2026-2027',
      academic_year_status: 'active',
      current_term: 'First Semester 2026',
    },
    kpis: {
      total_employees: 40,
      active_employees: 38,
      total_departments: 4,
      total_tasks: 80,
      completed_tasks: 60,
      pending_tasks: 20,
      overdue_tasks: 3,
      submitted_reports: 25,
      pending_reviews: 4,
      approved_reports: 18,
      revision_required: 2,
      completion_rate: 75,
      on_time_rate: 88.5,
      approval_rate: 85.7,
      institution_progress: 75,
      in_progress_tasks: 12,
      not_started_tasks: 5,
      late_tasks: 6,
      reports_pending: 1,
      reports_approved: 18,
      reports_needs_revision: 2,
      reports_rejected: 1,
      reports_under_review: 4,
      reports_late: 2,
      avg_kpi_achievement: 82,
      ai_validation_score: 0,
      department_performance: 9.5,
    },
    status_distribution: {
      tasks: { completed: 60, in_progress: 12, pending: 5, overdue: 3 },
      reports: { approved: 18, under_review: 4, revision_required: 2, rejected: 1, submitted: 5 },
    },
    department_performance: [
      {
        id: 1,
        name: 'College of Engineering',
        code: 'COE',
        employees_count: 12,
        tasks_count: 30,
        completed_count: 24,
        overdue_count: 1,
        reports_count: 8,
        completion_rate: 80,
        rank: 1,
      },
    ],
    monthly_achievements: [],
    critical_alerts: {
      overdue_tasks: [],
      pending_reviews_count: 4,
      revision_count: 2,
      open_escalations_count: 0,
      ocr_failed_count: 0,
    },
    ai_executive_summary: {
      available: false,
      generated: false,
      message: 'No AI insight available',
      content: null,
      generated_at: null,
      period: 'First Semester 2026',
      source: null,
      human_verification_required: true,
      advisory_only: true,
      disclaimer: null,
      total: 0,
      ...overrides,
    },
    operational_digest: {
      available: true,
      text: 'John Paul College has 38 active employees across 4 departments.',
      key_accomplishments: ['60 deliverables completed'],
      areas_needing_attention: ['3 overdue deliverables'],
      recommendations: ['Review overdue deliverables with department heads'],
      disclaimer: 'Deterministic digest computed from the live figures on this dashboard.',
    },
  }
}

function mockFetch(payload: AdminExecutiveDashboardData) {
  const fetchMock = vi.fn(async (input: RequestInfo | URL) => {
    const url = String(input)
    if (url.includes('/admin/ai-insights/generate-executive')) {
      return json({ success: true, message: 'created', data: { insight: { id: 1, type: 'EXECUTIVE_INSIGHT', content: 'AI content', generated_at: null } } }, 201)
    }
    if (url.includes('/admin/executive-dashboard')) {
      return json({ success: true, message: 'ok', data: payload })
    }
    throw new Error(`Unexpected request: ${url}`)
  })
  vi.stubGlobal('fetch', fetchMock)
  return fetchMock
}

afterEach(() => {
  vi.unstubAllGlobals()
  vi.clearAllMocks()
})

describe('AdminExecutiveReportPage AI insight display', () => {
  it('hides the AI section and shows no technical provider warning when no AI insight exists', async () => {
    mockFetch(dashboard())

    render(<AdminExecutiveReportPage />)

    expect(await screen.findByText('Institutional Executive Report')).toBeInTheDocument()
    expect(screen.getAllByText('System-computed · not AI').length).toBeGreaterThan(0)
    expect(screen.getByText('60 / 80')).toBeInTheDocument()

    expect(screen.queryByText(/AI-Generated Executive Insight/i)).not.toBeInTheDocument()
    expect(screen.queryByText(/No AI insight is available/i)).not.toBeInTheDocument()
    expect(screen.queryByText(/Provider/i)).not.toBeInTheDocument()
    expect(screen.queryByText(/no successful real AI request/i)).not.toBeInTheDocument()
  })

  it('renders a clearly labelled AI-generated insight when one exists', async () => {
    mockFetch(
      dashboard({
        available: true,
        generated: true,
        message: null,
        content: 'Key observations\n- Completion is healthy.\n\nActionable recommendations\n- Review overdue deliverables.',
        generated_at: '2026-11-24T08:00:00Z',
        source: 'ai_generated',
        disclaimer: 'AI-generated advisory insight based on the live metrics in this report.',
        total: 1,
      }),
    )

    render(<AdminExecutiveReportPage />)

    expect(await screen.findByText(/AI-Generated Executive Insight/i)).toBeInTheDocument()
    expect(screen.getByText('AI-generated')).toBeInTheDocument()
    expect(screen.getByText(/Completion is healthy/i)).toBeInTheDocument()
  })

  it('requests a fresh AI insight from the backend when the generate button is used', async () => {
    const fetchMock = mockFetch(dashboard())
    const user = userEvent.setup()

    render(<AdminExecutiveReportPage />)

    await screen.findByText('Institutional Executive Report')
    await user.click(screen.getByRole('button', { name: /Generate AI Insight/i }))

    await waitFor(() => {
      const called = fetchMock.mock.calls.some(([input]) =>
        String(input).includes('/admin/ai-insights/generate-executive'),
      )
      expect(called).toBe(true)
    })
  })
})
