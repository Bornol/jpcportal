import { render, screen } from '@testing-library/react'
import { MemoryRouter } from 'react-router-dom'
import { afterEach, describe, expect, it, vi } from 'vitest'
import AdminAiMonitoringPage from './AdminAiMonitoringPage'
import type { AdminAiMonitoringData } from '../../services/adminPortalService'

function json(payload: unknown, status = 200) {
  return {
    ok: status >= 200 && status < 300,
    status,
    json: async () => payload,
  }
}

const payload: AdminAiMonitoringData = {
  health: { status: 'operational', success_rate: 100, average_time_seconds: 0, total_pipelines: 3 },
  jobs: { queued: 0, processing: 0, completed: 1, failed: 1 },
  provider_status: {
    configured_provider: 'groq',
    model: 'openai/gpt-oss-120b',
    endpoint_configured: true,
    api_key_configured: true,
    configured: true,
    connected: true,
    live: true,
    data_source: 'live_database',
    data_source_label: 'Live Database',
    last_successful_ai_request: '2026-11-24T13:46:40+00:00',
    last_successful_analysis: null,
    is_sample_data: false,
    sample_data_present: false,
    note: null,
  },
  request_history: [
    {
      id: 7,
      report_id: 3,
      report: 'Quarterly report',
      analysis_type: 'report_analysis',
      provider: 'groq',
      model: 'openai/gpt-oss-120b',
      status: 'failed',
      error_message: 'AI provider rate limit for openai/gpt-oss-120b',
      started_at: '2026-11-24T10:00:00+00:00',
      completed_at: null,
      is_sample_data: false,
    },
  ],
  insight_history: [
    {
      id: 2,
      type: 'EXECUTIVE_INSIGHT',
      provider: 'groq',
      model: 'openai/gpt-oss-120b',
      scope: 'institution',
      status: 'completed',
      generated_at: '2026-11-24T13:46:40+00:00',
      is_sample_data: false,
    },
  ],
  error_logs: [
    {
      id: 7,
      report_id: 3,
      report: 'Quarterly report',
      analysis_type: 'report_analysis',
      provider: 'groq',
      model: 'openai/gpt-oss-120b',
      status: 'failed',
      error_message: 'AI provider rate limit for openai/gpt-oss-120b',
      started_at: '2026-11-24T10:00:00+00:00',
      completed_at: null,
      is_sample_data: false,
    },
  ],
  counts: { total_runs: 1, live_runs: 1, sample_runs: 0, failed_runs: 1 },
  latest_executive_insight: {
    id: 2,
    content: 'Executive summary grounded in live metrics.',
    generated_at: '2026-11-24T13:46:40+00:00',
    provider: 'groq',
    model: 'openai/gpt-oss-120b',
    period: 'First Semester 2026',
  },
}

afterEach(() => {
  vi.unstubAllGlobals()
  vi.clearAllMocks()
})

describe('AdminAiMonitoringPage', () => {
  it('shows provider status, request history, insight history and error logs from the API', async () => {
    vi.stubGlobal(
      'fetch',
      vi.fn(async () => json({ success: true, message: 'ok', data: payload })),
    )

    render(
      <MemoryRouter>
        <AdminAiMonitoringPage />
      </MemoryRouter>,
    )

    expect(await screen.findByText('Connected')).toBeInTheDocument()
    expect(screen.getAllByText('groq').length).toBeGreaterThan(0)
    expect(screen.getAllByText('openai/gpt-oss-120b').length).toBeGreaterThan(0)
    expect(screen.getByText('AI request history')).toBeInTheDocument()
    expect(screen.getByText('Insight generation history')).toBeInTheDocument()
    expect(screen.getByText('EXECUTIVE_INSIGHT')).toBeInTheDocument()
    expect(screen.getByText('AI provider rate limit for openai/gpt-oss-120b')).toBeInTheDocument()
    expect(screen.getByText('Executive summary grounded in live metrics.')).toBeInTheDocument()
  })
})
