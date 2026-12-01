import { useCallback, useEffect, useState } from 'react'
import { Link } from 'react-router-dom'
import { getAdminAiMonitoringStatus } from '../../services/adminPortalService'
import type { AdminAiMonitoringData, AdminAiRunItem } from '../../services/adminPortalService'
import { PATHS } from '../../routes/paths'

function formatDateTime(value: string | null): string {
  if (!value) return 'Never'
  const date = new Date(value)
  return Number.isNaN(date.getTime()) ? 'Unknown' : date.toLocaleString()
}

function StatusPill({ status }: { status: string | null }) {
  const normalised = (status ?? 'unknown').toLowerCase()
  const tone =
    normalised === 'completed' || normalised === 'success'
      ? 'bg-emerald-100 text-emerald-800'
      : normalised === 'failed' || normalised === 'error'
        ? 'bg-red-100 text-red-800'
        : normalised === 'processing' || normalised === 'running'
          ? 'bg-blue-100 text-blue-800'
          : 'bg-slate-100 text-slate-700'

  return (
    <span className={`text-[10px] px-2 py-0.5 rounded-full font-bold uppercase tracking-wide ${tone}`}>
      {status ?? 'unknown'}
    </span>
  )
}

function RunTable({ runs, emptyMessage }: { runs: AdminAiRunItem[]; emptyMessage: string }) {
  if (runs.length === 0) {
    return <p className="text-xs text-slate-500 italic">{emptyMessage}</p>
  }

  return (
    <div className="overflow-x-auto">
      <table className="w-full text-xs text-left">
        <thead className="text-slate-500 uppercase text-[10px] tracking-wider border-b border-slate-200">
          <tr>
            <th className="py-2 pr-3">Run</th>
            <th className="py-2 pr-3">Report</th>
            <th className="py-2 pr-3">Provider / Model</th>
            <th className="py-2 pr-3">Status</th>
            <th className="py-2 pr-3">Started</th>
            <th className="py-2">Completed</th>
          </tr>
        </thead>
        <tbody className="divide-y divide-slate-100">
          {runs.map(run => (
            <tr key={run.id} className="align-top">
              <td className="py-2.5 pr-3 font-semibold text-slate-800">
                #{run.id}
                {run.is_sample_data ? (
                  <span className="ml-2 text-[9px] font-bold uppercase text-amber-700 bg-amber-100 rounded px-1.5 py-0.5">
                    sample
                  </span>
                ) : null}
              </td>
              <td className="py-2.5 pr-3 text-slate-600">
                {run.report ? `#${run.report_id} · ${run.report}` : '—'}
              </td>
              <td className="py-2.5 pr-3 text-slate-600">
                {run.provider ?? 'unknown'}
                {run.model ? <span className="block text-[10px] text-slate-400">{run.model}</span> : null}
              </td>
              <td className="py-2.5 pr-3"><StatusPill status={run.status} /></td>
              <td className="py-2.5 pr-3 text-slate-500">{formatDateTime(run.started_at)}</td>
              <td className="py-2.5 text-slate-500">{formatDateTime(run.completed_at)}</td>
            </tr>
          ))}
        </tbody>
      </table>
    </div>
  )
}

export default function AdminAiMonitoringPage() {
  const [data, setData] = useState<AdminAiMonitoringData | null>(null)
  const [loading, setLoading] = useState(true)
  const [error, setError] = useState<string | null>(null)

  const load = useCallback(async () => {
    setLoading(true)
    setError(null)
    try {
      const res = await getAdminAiMonitoringStatus()
      setData(res.data)
    } catch {
      setError('Unable to load AI monitoring data. Please try again.')
    } finally {
      setLoading(false)
    }
  }, [])

  useEffect(() => {
    load()
  }, [load])

  const provider = data?.provider_status

  return (
    <div className="p-6 space-y-6 max-w-7xl mx-auto">
      <div className="flex flex-wrap justify-between items-start gap-3">
        <div>
          <h1 className="text-2xl font-bold text-gray-900">AI &amp; NLP Monitoring</h1>
          <p className="text-sm text-gray-500 mt-0.5">
            Artificial Intelligence and Natural Language Processing — provider status, request history and errors
          </p>
        </div>
        <div className="flex items-center gap-2">
          <Link
            to={PATHS.adminOcrMonitoring}
            className="px-4 py-2 bg-white border border-gray-200 rounded-xl text-xs font-bold text-gray-700 hover:bg-gray-50"
          >
            OCR Dashboard
          </Link>
          <button
            onClick={load}
            className="px-4 py-2 bg-blue-600 text-white rounded-xl text-xs font-bold hover:bg-blue-700"
          >
            Refresh
          </button>
        </div>
      </div>

      {loading ? (
        <div className="space-y-3">
          {[...Array(4)].map((_, i) => <div key={i} className="h-20 bg-gray-100 rounded-2xl animate-pulse" />)}
        </div>
      ) : error ? (
        <div className="rounded-2xl border border-red-200 bg-red-50 px-5 py-4 text-sm text-red-700">{error}</div>
      ) : data && provider ? (
        <>
          {/* Provider & connection status */}
          <section className="bg-white border border-gray-200 rounded-3xl shadow-sm p-6 sm:p-8 space-y-5">
            <div className="flex flex-wrap items-center justify-between gap-3">
              <h2 className="text-sm font-bold uppercase tracking-wide text-gray-700">Provider & connection status</h2>
              <span
                className={`inline-flex items-center gap-2 rounded-full px-3 py-1 text-xs font-bold ${
                  provider.connected
                    ? 'bg-emerald-50 text-emerald-700'
                    : provider.configured
                      ? 'bg-amber-50 text-amber-700'
                      : 'bg-red-50 text-red-700'
                }`}
              >
                <span
                  className={`w-2 h-2 rounded-full ${
                    provider.connected ? 'bg-emerald-500' : provider.configured ? 'bg-amber-500' : 'bg-red-500'
                  }`}
                  aria-hidden="true"
                />
                {provider.connected ? 'Connected' : provider.configured ? 'Configured · awaiting successful request' : 'Not configured'}
              </span>
            </div>

            <div className="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-4 gap-4 text-xs">
              <div className="rounded-2xl bg-gray-50 border border-gray-100 p-4">
                <p className="text-[10px] font-bold uppercase tracking-wide text-gray-400">Provider</p>
                <p className="mt-1 text-sm font-bold text-gray-900">{provider.configured_provider || 'Not set'}</p>
              </div>
              <div className="rounded-2xl bg-gray-50 border border-gray-100 p-4">
                <p className="text-[10px] font-bold uppercase tracking-wide text-gray-400">Model</p>
                <p className="mt-1 text-sm font-bold text-gray-900 break-all">{provider.model ?? 'Not set'}</p>
              </div>
              <div className="rounded-2xl bg-gray-50 border border-gray-100 p-4">
                <p className="text-[10px] font-bold uppercase tracking-wide text-gray-400">Data source</p>
                <p className="mt-1 text-sm font-bold text-gray-900">{provider.data_source_label}</p>
              </div>
              <div className="rounded-2xl bg-gray-50 border border-gray-100 p-4">
                <p className="text-[10px] font-bold uppercase tracking-wide text-gray-400">Last successful request</p>
                <p className="mt-1 text-sm font-bold text-gray-900">{formatDateTime(provider.last_successful_ai_request)}</p>
              </div>
              <div className="rounded-2xl bg-gray-50 border border-gray-100 p-4">
                <p className="text-[10px] font-bold uppercase tracking-wide text-gray-400">Endpoint configured</p>
                <p className="mt-1 text-sm font-bold text-gray-900">{provider.endpoint_configured ? 'Yes' : 'No'}</p>
              </div>
              <div className="rounded-2xl bg-gray-50 border border-gray-100 p-4">
                <p className="text-[10px] font-bold uppercase tracking-wide text-gray-400">API key configured</p>
                <p className="mt-1 text-sm font-bold text-gray-900">{provider.api_key_configured ? 'Yes' : 'No'}</p>
              </div>
              <div className="rounded-2xl bg-gray-50 border border-gray-100 p-4">
                <p className="text-[10px] font-bold uppercase tracking-wide text-gray-400">Live runs</p>
                <p className="mt-1 text-sm font-bold text-gray-900">{data.counts.live_runs}</p>
              </div>
              <div className="rounded-2xl bg-gray-50 border border-gray-100 p-4">
                <p className="text-[10px] font-bold uppercase tracking-wide text-gray-400">Failed runs</p>
                <p className="mt-1 text-sm font-bold text-gray-900">{data.counts.failed_runs}</p>
              </div>
            </div>

            {provider.note ? (
              <p className="text-xs text-amber-800 bg-amber-50 border border-amber-200 rounded-lg px-3 py-2">
                {provider.note}
              </p>
            ) : null}

            {provider.sample_data_present ? (
              <p className="text-xs text-slate-600 bg-slate-50 border border-slate-200 rounded-lg px-3 py-2">
                Development/sample AI rows are present. They are labelled <strong>sample</strong> in the history below and are excluded from live counts.
              </p>
            ) : null}
          </section>

          {/* Latest executive insight provenance */}
          <section className="bg-white border border-gray-200 rounded-3xl shadow-sm p-6 sm:p-8 space-y-3">
            <h2 className="text-sm font-bold uppercase tracking-wide text-gray-700">Latest AI executive insight</h2>
            {data.latest_executive_insight ? (
              <div className="text-xs text-slate-600 space-y-2">
                <p>
                  Generated {formatDateTime(data.latest_executive_insight.generated_at)} ·{' '}
                  {data.latest_executive_insight.provider ?? 'unknown provider'}
                  {data.latest_executive_insight.model ? ` (${data.latest_executive_insight.model})` : ''}
                </p>
                <p className="text-sm text-gray-800 leading-relaxed whitespace-pre-line">
                  {data.latest_executive_insight.content}
                </p>
              </div>
            ) : (
              <p className="text-xs text-slate-500 italic">
                No AI-generated executive insight has been recorded yet. Generate one from the Executive Report.
              </p>
            )}
          </section>

          {/* Request history */}
          <section className="bg-white border border-gray-200 rounded-3xl shadow-sm p-6 sm:p-8 space-y-4">
            <div className="flex flex-wrap items-center justify-between gap-2">
              <h2 className="text-sm font-bold uppercase tracking-wide text-gray-700">AI request history</h2>
              <span className="text-[10px] font-bold uppercase tracking-wide text-slate-500 bg-slate-100 rounded-full px-2.5 py-0.5">
                {data.counts.total_runs} run(s)
              </span>
            </div>
            <RunTable
              runs={data.request_history}
              emptyMessage="No AI analysis runs have been recorded in the database yet."
            />
          </section>

          {/* Insight generation history */}
          <section className="bg-white border border-gray-200 rounded-3xl shadow-sm p-6 sm:p-8 space-y-4">
            <div className="flex flex-wrap items-center justify-between gap-2">
              <h2 className="text-sm font-bold uppercase tracking-wide text-gray-700">Insight generation history</h2>
              <span className="text-[10px] font-bold uppercase tracking-wide text-slate-500 bg-slate-100 rounded-full px-2.5 py-0.5">
                {data.insight_history.length} record(s)
              </span>
            </div>
            {data.insight_history.length === 0 ? (
              <p className="text-xs text-slate-500 italic">No AI insight generations have been recorded yet.</p>
            ) : (
              <div className="overflow-x-auto">
                <table className="w-full text-xs text-left">
                  <thead className="text-slate-500 uppercase text-[10px] tracking-wider border-b border-slate-200">
                    <tr>
                      <th className="py-2 pr-3">Insight</th>
                      <th className="py-2 pr-3">Type</th>
                      <th className="py-2 pr-3">Provider / Model</th>
                      <th className="py-2 pr-3">Status</th>
                      <th className="py-2">Generated</th>
                    </tr>
                  </thead>
                  <tbody className="divide-y divide-slate-100">
                    {data.insight_history.map(insight => (
                      <tr key={insight.id} className="align-top">
                        <td className="py-2.5 pr-3 font-semibold text-slate-800">
                          #{insight.id}
                          {insight.is_sample_data ? (
                            <span className="ml-2 text-[9px] font-bold uppercase text-amber-700 bg-amber-100 rounded px-1.5 py-0.5">
                              sample
                            </span>
                          ) : null}
                        </td>
                        <td className="py-2.5 pr-3 text-slate-600">{insight.type ?? 'unknown'}</td>
                        <td className="py-2.5 pr-3 text-slate-600">
                          {insight.provider ?? 'unknown'}
                          {insight.model ? <span className="block text-[10px] text-slate-400">{insight.model}</span> : null}
                        </td>
                        <td className="py-2.5 pr-3"><StatusPill status={insight.status} /></td>
                        <td className="py-2.5 text-slate-500">{formatDateTime(insight.generated_at)}</td>
                      </tr>
                    ))}
                  </tbody>
                </table>
              </div>
            )}
          </section>

          {/* Error logs */}
          <section className="bg-white border border-gray-200 rounded-3xl shadow-sm p-6 sm:p-8 space-y-4">
            <h2 className="text-sm font-bold uppercase tracking-wide text-gray-700">Error logs</h2>
            {data.error_logs.length === 0 ? (
              <p className="text-xs text-emerald-700 bg-emerald-50 border border-emerald-100 rounded-lg px-3 py-2">
                No AI request errors have been recorded.
              </p>
            ) : (
              <ul className="space-y-2">
                {data.error_logs.map(run => (
                  <li key={run.id} className="rounded-xl border border-red-100 bg-red-50/60 px-4 py-3 text-xs">
                    <div className="flex flex-wrap items-center gap-2">
                      <StatusPill status={run.status ?? 'failed'} />
                      <span className="font-bold text-gray-800">Run #{run.id}</span>
                      <span className="text-gray-500">
                        {run.provider ?? 'unknown'}{run.model ? ` · ${run.model}` : ''} · {formatDateTime(run.started_at)}
                      </span>
                    </div>
                    <p className="mt-1 text-red-800 break-words">{run.error_message ?? 'No error message was recorded.'}</p>
                  </li>
                ))}
              </ul>
            )}
          </section>
        </>
      ) : null}
    </div>
  )
}
