import { render, screen, waitFor, within } from '@testing-library/react'
import { MemoryRouter, Route, Routes } from 'react-router-dom'
import { afterEach, describe, expect, it, vi } from 'vitest'
import EmployeeReportDetailPage from './EmployeeReportDetailPage'

function json(payload: unknown, status = 200) {
  return {
    ok: status >= 200 && status < 300,
    status,
    json: async () => payload,
  }
}

const mockReportWithAi = {
  id: 42,
  title: 'End of Term Faculty Report',
  version: 1,
  status: 'submitted',
  is_late: false,
  report_type: 'Monthly Accomplishment',
  reporting_period: 'Oct 2026',
  task_title: 'Prepare Term Evaluation',
  task_id: 10,
  submitted_at: '2026-10-30T10:00:00Z',
  created_at: '2026-10-29T10:00:00Z',
  updated_at: '2026-10-30T10:00:00Z',
  content: 'Completed all grading and student advisory tasks on time.',
  accomplishments: 'Delivered grades for 4 sections.',
  completed_tasks: 'Graded finals; uploaded records.',
  challenges_encountered: 'Internet latency during LMS upload.',
  next_plans: 'Prepare syllabus for upcoming semester.',
  references: 'Curriculum guide v2.1',
  files: [],
  ai_summary_status: 'generated',
  ai_summary: {
    status: 'generated',
    executive_summary: 'Employee completed grading and student consultations for all assigned academic sections.',
    summary_of_accomplishments: ['Completed grading for 4 class sections.', 'Maintained zero discrepancy in marks.'],
    completed_tasks_summary: ['Graded 180 final exams.', 'Submitted records to registrar portal.'],
    challenges_encountered: ['Intermittent portal downtime resolved through retry.'],
    recommendations: ['Maintain backup spreadsheets for offline grades.'],
    next_steps: ['Prepare syllabus and coursework outlines.'],
    generated_at: '2026-10-30T10:05:00Z',
    disclaimer: 'AI-generated summary based on the submitted report. Verify against the original report before making official decisions.',
  },
}

const mockReportWithoutAi = {
  ...mockReportWithAi,
  ai_summary_status: 'not_generated',
  ai_summary: null,
}

function stubGetReport(reportPayload: unknown) {
  vi.stubGlobal(
    'fetch',
    vi.fn((input: RequestInfo | URL) => {
      const url = String(input)
      if (url.includes('/employee/reports/42')) {
        return Promise.resolve(json({ success: true, data: reportPayload }))
      }
      if (url.includes('/reports/42/timeline')) {
        return Promise.resolve(json({ success: true, data: [] }))
      }
      return Promise.resolve(json({ success: true, data: null }))
    }),
  )
}

function renderDetailPage() {
  return render(
    <MemoryRouter initialEntries={['/employee/reports/42']}>
      <Routes>
        <Route path="/employee/reports/:reportId" element={<EmployeeReportDetailPage />} />
      </Routes>
    </MemoryRouter>,
  )
}

describe('EmployeeReportDetailPage AI Summary & Professional Disclaimer', () => {
  afterEach(() => {
    vi.restoreAllMocks()
    vi.unstubAllGlobals()
  })

  it('renders the complete AI summary layout and replaces old notice with the new professional disclaimer', async () => {
    stubGetReport(mockReportWithAi)
    renderDetailPage()

    // Waits for data to load
    await waitFor(() => {
      expect(screen.getByText('End of Term Faculty Report')).toBeInTheDocument()
    })

    // Scopes queries to the AI-Generated Summary section
    const aiSection = screen.getByRole('heading', { level: 3, name: /AI-Generated Summary/i }).closest('section')!
    expect(aiSection).toBeTruthy()

    // Preserves all 6 sections of the AI summary layout
    expect(within(aiSection).getByText('Executive Summary')).toBeInTheDocument()
    expect(
      within(aiSection).getByText(
        'Employee completed grading and student consultations for all assigned academic sections.',
      ),
    ).toBeInTheDocument()

    expect(within(aiSection).getByText('Summary of Accomplishments')).toBeInTheDocument()
    expect(within(aiSection).getByText('Completed grading for 4 class sections.')).toBeInTheDocument()

    expect(within(aiSection).getByText('Completed Tasks Summary')).toBeInTheDocument()
    expect(within(aiSection).getByText('Graded 180 final exams.')).toBeInTheDocument()

    expect(within(aiSection).getByText('Challenges Encountered')).toBeInTheDocument()
    expect(
      within(aiSection).getByText('Intermittent portal downtime resolved through retry.'),
    ).toBeInTheDocument()

    expect(within(aiSection).getByText('Recommendations')).toBeInTheDocument()
    expect(
      within(aiSection).getByText('Maintain backup spreadsheets for offline grades.'),
    ).toBeInTheDocument()

    expect(within(aiSection).getByText('Next Steps')).toBeInTheDocument()
    expect(
      within(aiSection).getByText('Prepare syllabus and coursework outlines.'),
    ).toBeInTheDocument()

    // Verifies the NEW professional disclaimer banner is rendered directly below the summary
    const newNotice =
      "AI-generated summary for reference only. This summary is based on the employee's submitted report and may not contain all details. Review the original report and supporting documents before making any official decisions."
    expect(within(aiSection).getByText(newNotice)).toBeInTheDocument()

    const disclaimerBanner = within(aiSection).getByRole('note', { name: /AI summary disclaimer/i })
    expect(disclaimerBanner).toBeInTheDocument()
    expect(disclaimerBanner.className).toContain('bg-amber-50')
    expect(disclaimerBanner.className).toContain('border-amber-200')

    // Verifies the OLD notice is NOT displayed
    expect(
      within(aiSection).queryByText(
        'AI-generated summary based on the submitted report. Verify against the original report before making official decisions.',
      ),
    ).not.toBeInTheDocument()
  })

  it('does NOT display the disclaimer when no AI summary is generated', async () => {
    stubGetReport(mockReportWithoutAi)
    renderDetailPage()

    await waitFor(() => {
      expect(screen.getByText('End of Term Faculty Report')).toBeInTheDocument()
    })

    // Shows empty placeholder
    expect(
      screen.getByText('No JPC AIDE summary is available yet. Use “Generate JPC AIDE Summary” after submission.'),
    ).toBeInTheDocument()

    // Does not display disclaimer banner
    expect(screen.queryByRole('note', { name: /AI summary disclaimer/i })).not.toBeInTheDocument()
    expect(
      screen.queryByText(/AI-generated summary for reference only/i),
    ).not.toBeInTheDocument()
  })
})
