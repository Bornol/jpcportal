import { useCallback, useEffect, useState } from 'react'
import {
  generateAdminExecutiveAiInsight,
  getAdminExecutiveDashboard,
} from '../../services/adminPortalService'
import type { AdminExecutiveDashboardData } from '../../services/adminPortalService'
import AiInsightContent from '../../components/admin/AiInsightContent'

export default function AdminExecutiveReportPage() {
  const [data, setData] = useState<AdminExecutiveDashboardData | null>(null)
  const [loading, setLoading] = useState(true)
  const [generatingAi, setGeneratingAi] = useState(false)
  const [aiNotice, setAiNotice] = useState<string | null>(null)

  const loadReport = useCallback(async () => {
    const res = await getAdminExecutiveDashboard()
    setData(res.data)
  }, [])

  useEffect(() => {
    loadReport().finally(() => setLoading(false))
  }, [loadReport])

  const handleGenerateAiInsight = async () => {
    setGeneratingAi(true)
    setAiNotice(null)
    try {
      await generateAdminExecutiveAiInsight()
      await loadReport()
    } catch {
      // Deliberately neutral: no provider names, model IDs, endpoints or API
      // error text may surface in the Executive Report.
      setAiNotice('AI insight generation is unavailable right now. The report data below is unaffected.')
    } finally {
      setGeneratingAi(false)
    }
  }

  if (loading || !data) {
    return <div className="p-8 text-center text-gray-500">Generating Executive Report...</div>
  }

  const { institution, kpis, department_performance, ai_executive_summary, operational_digest } = data
  const aiInsightAvailable = Boolean(
    ai_executive_summary.available && ai_executive_summary.content?.trim(),
  )

  let sectionNumber = 0
  const nextSection = () => ++sectionNumber

  return (
    <div className="executive-report p-6 max-w-5xl mx-auto space-y-6">
      <div className="flex flex-wrap justify-between items-center gap-3 print:hidden">
        <h1 className="text-2xl font-bold text-gray-900">Institutional Executive Report</h1>
        <div className="flex items-center gap-2">
          <button
            onClick={handleGenerateAiInsight}
            disabled={generatingAi}
            className="px-5 py-2.5 bg-indigo-600 text-white font-semibold text-xs rounded-xl shadow-sm hover:bg-indigo-700 disabled:opacity-60 flex items-center gap-2"
          >
            <span>✨</span> {generatingAi ? 'Generating AI insight…' : 'Generate AI Insight'}
          </button>
          <button
            onClick={() => window.print()}
            className="px-5 py-2.5 bg-blue-600 text-white font-semibold text-xs rounded-xl shadow-sm hover:bg-blue-700 flex items-center gap-2"
          >
            <span>🖨️</span> Print / Save PDF
          </button>
        </div>
      </div>

      {aiNotice ? (
        <p className="text-[13px] font-normal text-slate-600 bg-slate-50 border border-slate-200 rounded-lg px-3 py-2 print:hidden">
          {aiNotice}
        </p>
      ) : null}

      <div className="bg-white border border-gray-200 rounded-3xl p-6 sm:p-12 shadow-sm space-y-8 print:border-none print:shadow-none print:p-0">
        {/* Formal Header */}
        <div className="text-center border-b border-gray-200 pb-6 space-y-1">
          <h2 className="text-2xl font-bold text-gray-900 tracking-tight">{institution.name}</h2>
          <p className="text-[11px] uppercase font-semibold text-gray-500 tracking-widest">Office of Academic & Administrative Progress Monitoring</p>
          <p className="text-[12px] font-normal text-gray-400">Term: {institution.academic_year} · Date Generated: {new Date().toLocaleDateString()}</p>
        </div>

        {/* Executive Overview — system-computed, explicitly not AI */}
        <div className="space-y-3">
          <div className="flex flex-wrap items-center gap-2">
            <h3 className="text-[20px] font-bold leading-snug text-gray-900 border-l-4 border-blue-600 pl-3">
              {nextSection()}. Executive Overview
            </h3>
            <span className="text-[11px] font-semibold uppercase tracking-wide text-slate-600 bg-slate-100 rounded-full px-2.5 py-0.5">
              System-computed · not AI
            </span>
          </div>
          {operational_digest.available ? (
            <p className="text-[15px] font-normal leading-[1.6] text-gray-700 break-words [overflow-wrap:anywhere]">{operational_digest.text}</p>
          ) : (
            <p className="text-[15px] font-normal leading-[1.6] text-gray-500 italic">No operational summary can be computed for this period.</p>
          )}
        </div>

        {/* AI-Generated Executive Insight — hidden entirely when unavailable */}
        {aiInsightAvailable ? (
          <div className="space-y-3">
            <div className="flex flex-wrap items-center gap-2">
              <h3 className="text-[20px] font-bold leading-snug text-gray-900 border-l-4 border-indigo-600 pl-3">
                {nextSection()}. AI-Generated Executive Insight
              </h3>
              <span className="text-[11px] font-semibold uppercase tracking-wide text-indigo-700 bg-indigo-50 border border-indigo-200 rounded-full px-2.5 py-0.5">
                AI-generated
              </span>
            </div>
            <AiInsightContent content={ai_executive_summary.content ?? ''} />
            <p className="text-[11px] font-normal leading-relaxed text-gray-500 break-words">
              {ai_executive_summary.disclaimer}
              {ai_executive_summary.generated_at
                ? ` Generated ${new Date(ai_executive_summary.generated_at).toLocaleString()}.`
                : ''}
            </p>
          </div>
        ) : null}

        {/* Core Metrics Table */}
        <div className="space-y-3">
          <div className="flex flex-wrap items-center gap-2">
            <h3 className="text-[20px] font-bold leading-snug text-gray-900 border-l-4 border-blue-600 pl-3">
              {nextSection()}. Core Key Performance Indicators
            </h3>
            <span className="text-[11px] font-semibold uppercase tracking-wide text-slate-600 bg-slate-100 rounded-full px-2.5 py-0.5">
              System-computed
            </span>
          </div>
          <div className="grid grid-cols-2 sm:grid-cols-4 gap-4 text-center">
            <div className="p-4 bg-gray-50 rounded-2xl border border-gray-100">
              <span className="text-[11px] text-gray-500 font-semibold uppercase block">Progress</span>
              <span className="text-2xl font-bold text-blue-600 block mt-1">{kpis.institution_progress}%</span>
            </div>
            <div className="p-4 bg-gray-50 rounded-2xl border border-gray-100">
              <span className="text-[11px] text-gray-500 font-semibold uppercase block">Deliverables</span>
              <span className="text-2xl font-bold text-gray-900 block mt-1">{kpis.completed_tasks} / {kpis.total_tasks}</span>
            </div>
            <div className="p-4 bg-gray-50 rounded-2xl border border-gray-100">
              <span className="text-[11px] text-gray-500 font-semibold uppercase block">On-Time Rate</span>
              <span className="text-2xl font-bold text-teal-600 block mt-1">{kpis.on_time_rate}%</span>
            </div>
            <div className="p-4 bg-gray-50 rounded-2xl border border-gray-100">
              <span className="text-[11px] text-gray-500 font-semibold uppercase block">Approval Rate</span>
              <span className="text-2xl font-bold text-purple-600 block mt-1">{kpis.approval_rate}%</span>
            </div>
          </div>
        </div>

        {/* Department Breakdown */}
        <div className="space-y-3">
          <h3 className="text-[20px] font-bold leading-snug text-gray-900 border-l-4 border-blue-600 pl-3">
            {nextSection()}. Department Performance Summary
          </h3>
          <div className="w-full overflow-x-auto">
            <table className="w-full min-w-[520px] text-[14px] font-normal text-left border border-gray-200">
              <thead className="bg-gray-100 font-semibold text-gray-700">
                <tr>
                  <th className="p-2.5 border">Rank</th>
                  <th className="p-2.5 border">Department</th>
                  <th className="p-2.5 border">Faculty</th>
                  <th className="p-2.5 border">Completed Tasks</th>
                  <th className="p-2.5 border text-right">Completion Rate</th>
                </tr>
              </thead>
              <tbody>
                {department_performance.map(d => (
                  <tr key={d.id} className="border-t">
                    <td className="p-2.5 border font-semibold">#{d.rank}</td>
                    <td className="p-2.5 border font-semibold">{d.name}</td>
                    <td className="p-2.5 border">{d.employees_count}</td>
                    <td className="p-2.5 border">{d.completed_count} of {d.tasks_count}</td>
                    <td className="p-2.5 border text-right font-semibold text-blue-600">{d.completion_rate}%</td>
                  </tr>
                ))}
              </tbody>
            </table>
          </div>
        </div>

        {/* System-strategic guidance — not AI */}
        <div className="space-y-3">
          <div className="flex flex-wrap items-center gap-2">
            <h3 className="text-[20px] font-bold leading-snug text-gray-900 border-l-4 border-blue-600 pl-3">
              {nextSection()}. Operational Recommendations
            </h3>
            <span className="text-[11px] font-semibold uppercase tracking-wide text-slate-600 bg-slate-100 rounded-full px-2.5 py-0.5">
              System-computed · not AI
            </span>
          </div>
          {operational_digest.recommendations.length > 0 ? (
            <ul className="text-[14px] font-normal leading-[1.6] text-gray-700 space-y-2 pl-5 list-disc break-words">
              {operational_digest.recommendations.map((r: string, idx: number) => <li key={idx} className="pl-1 [overflow-wrap:anywhere]">{r}</li>)}
            </ul>
          ) : (
            <p className="text-[14px] font-normal text-gray-500 italic">No recommendations generated for this period.</p>
          )}
          <p className="text-[11px] font-normal leading-relaxed text-gray-400 break-words">{operational_digest.disclaimer}</p>
        </div>
      </div>
    </div>
  )
}
