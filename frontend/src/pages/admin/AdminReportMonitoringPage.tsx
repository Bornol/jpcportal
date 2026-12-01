import { useState } from 'react'
import { useNavigate } from 'react-router-dom'
import {
  getAdminMonitoringOptions,
  getAdminReportAiValidation,
  getAdminReportMonitoring,
  validateAdminReportAi,
  type ReportAiValidationData,
  type ReportMonitoringSummary,
} from '../../services/adminDashboardService'
import { useAdminResource } from '../../hooks/useAdminResource'
import {
  AdminPage,
  Badge,
  EmptyState,
  ErrorPanel,
  Field,
  FilterBar,
  LoadingPanel,
  Pagination,
  Panel,
  SampleDataNotice,
  Select,
  StatCard,
  StatusBadge,
  Table,
  Td,
  TextInput,
  Th,
  num,
  pct,
  shortDate,
} from '../../components/admin/AdminUi'
import { DonutChart, type ChartDatum } from '../../components/admin/AdminCharts'
import { adminReportDetailPath } from '../../routes/paths'

const UNAVAILABLE = 'AI Validation Unavailable'

/**
 * Admin section 10 - Report monitoring.
 *
 * AI scores are shown only when a completed run from the configured real AI
 * provider exists. Seeded `jpc.sample` rows remain in MySQL for audit but are
 * excluded from every live value on this page.
 */
export default function AdminReportMonitoringPage() {
  const navigate = useNavigate()
  const [departmentId, setDepartmentId] = useState('')
  const [employeeId, setEmployeeId] = useState('')
  const [status, setStatus] = useState('')
  const [search, setSearch] = useState('')
  const [lateOnly, setLateOnly] = useState(false)
  const [page, setPage] = useState(1)
  const [validatingId, setValidatingId] = useState<number | null>(null)
  const [action, setAction] = useState<{ type: 'success' | 'error'; message: string } | null>(null)
  const [detailId, setDetailId] = useState<number | null>(null)
  const [detail, setDetail] = useState<ReportAiValidationData | null>(null)
  const [detailLoading, setDetailLoading] = useState(false)
  const [detailError, setDetailError] = useState<string | null>(null)

  const options = useAdminResource(() => getAdminMonitoringOptions())
  const resource = useAdminResource(
    () =>
      getAdminReportMonitoring({
        department_id: departmentId,
        employee_id: employeeId,
        status: lateOnly ? 'late' : status,
        search,
        page,
        per_page: 15,
      }),
    [departmentId, employeeId, status, search, lateOnly, page],
  )

  const data = resource.data
  const summary: Partial<ReportMonitoringSummary> = data?.summary ?? {}

  const reportChart: ChartDatum[] = data
    ? [
        { key: 'approved', label: 'Approved', value: summary.approved ?? 0, colour: '#16a34a' },
        { key: 'pending', label: 'Pending', value: summary.pending ?? 0, colour: '#d97706' },
        { key: 'returned', label: 'Returned', value: summary.returned ?? 0, colour: '#dc2626' },
        {
          key: 'other',
          label: 'Draft / closed',
          value: Math.max(
            0,
            (summary.total ?? 0) -
              (summary.approved ?? 0) -
              (summary.pending ?? 0) -
              (summary.returned ?? 0),
          ),
          colour: '#7c3aed',
        },
      ]
    : []

  const aiResults = {
    genuine: (data?.items ?? []).filter(
      (report) => report.ai_validation_available && report.ai_validation_score !== null,
    ).length,
    unavailable: (data?.items ?? []).filter(
      (report) => !report.ai_validation_available || report.ai_validation_score === null,
    ).length,
    sampleExcluded: (data?.items ?? []).filter(
      (report) => report.ai_validation_provenance === 'sample_excluded',
    ).length,
  }

  const apply = (setter: (value: string) => void) => (value: string) => {
    setter(value)
    setPage(1)
  }

  const loadDetail = async (reportId: number) => {
    setDetailId(reportId)
    setDetail(null)
    setDetailError(null)
    setDetailLoading(true)
    try {
      const response = await getAdminReportAiValidation(reportId)
      setDetail(response.data ?? null)
    } catch {
      setDetailError(UNAVAILABLE)
    } finally {
      setDetailLoading(false)
    }
  }

  const handleValidate = async (reportId: number, force = false) => {
    setValidatingId(reportId)
    setAction(null)
    try {
      const response = await validateAdminReportAi(reportId, force)
      const validation = response.data?.validation
      resource.reload()
      if (detailId === reportId) {
        await loadDetail(reportId)
      }
      setAction({
        type: validation?.is_available ? 'success' : 'error',
        message: validation?.is_available
          ? 'AI validation completed using the configured provider.'
          : UNAVAILABLE,
      })
    } catch {
      resource.reload()
      setAction({ type: 'error', message: UNAVAILABLE })
    } finally {
      setValidatingId(null)
    }
  }

  return (
    <AdminPage title="Report Monitoring" subtitle="Submission, review and validation status of every report">
      <FilterBar>
        <Field label="Department">
          <Select
            value={departmentId}
            onChange={apply(setDepartmentId)}
            options={(options.data?.departments ?? []).map((d) => ({ value: d.id, label: d.name }))}
            placeholder="All departments"
          />
        </Field>
        <Field label="Employee">
          <Select
            value={employeeId}
            onChange={apply(setEmployeeId)}
            options={(options.data?.employees ?? []).map((e) => ({ value: e.id, label: e.name }))}
            placeholder="All employees"
          />
        </Field>
        <Field label="Status">
          <Select
            value={status}
            onChange={apply(setStatus)}
            options={options.data?.report_statuses ?? []}
            placeholder="All statuses"
          />
        </Field>
        <Field label="Search" className="flex-1 min-w-[180px]">
          <TextInput value={search} onChange={apply(setSearch)} placeholder="Report title" />
        </Field>
        <button
          type="button"
          onClick={() => {
            setLateOnly((value) => !value)
            setPage(1)
          }}
          className={`px-4 py-2 rounded-lg text-sm font-bold border transition ${
            lateOnly
              ? 'bg-red-600 text-white border-red-600'
              : 'bg-white text-slate-700 border-slate-300 hover:bg-slate-50'
          }`}
        >
          Late only
        </button>
      </FilterBar>

      {resource.loading ? (
        <LoadingPanel label="Loading report monitoring" />
      ) : resource.error || !data ? (
        <ErrorPanel message={resource.error ?? 'Unable to load report monitoring.'} onRetry={resource.reload} />
      ) : (
        <div className="space-y-6">
          <div className="grid grid-cols-2 lg:grid-cols-6 gap-4">
            <StatCard
              label="Total Reports"
              value={num(summary.total ?? data.meta.total)}
              tone="info"
              size="large"
            />
            <StatCard
              label="Approved Reports"
              value={num(summary.approved ?? 0)}
              tone="ok"
              size="large"
            />
            <StatCard
              label="Pending Reports"
              value={num(summary.pending ?? 0)}
              tone="warn"
              size="large"
            />
            <StatCard
              label="Returned Reports"
              value={num(summary.returned ?? summary.revision_required ?? 0)}
              tone="danger"
              size="large"
            />
            <StatCard label="Submitted" value={num(summary.submitted ?? 0)} size="large" />
            <StatCard
              label="Late"
              value={num(summary.late ?? 0)}
              tone={(summary.late ?? 0) > 0 ? 'danger' : 'ok'}
              size="large"
            />
          </div>

          {action ? (
            <div
              className={`rounded-xl border px-4 py-3 text-sm font-semibold ${
                action.type === 'success'
                  ? 'bg-emerald-50 border-emerald-200 text-emerald-800'
                  : 'bg-red-50 border-red-200 text-red-800'
              }`}
              role="status"
            >
              {action.message}
            </div>
          ) : null}

          <Panel
            title="Report Monitoring Chart"
            description="Status distribution for the current report filters"
            actions={<Badge tone="info">{num(data.meta.total)} reports</Badge>}
          >
            <DonutChart
              data={reportChart}
              centreLabel="reports"
              centreValue={num(summary.total ?? data.meta.total)}
              layout="inline"
              size="large"
              emptyMessage="No reports recorded for these filters."
            />
          </Panel>

          <Panel
            title="AI Validation Results"
            description="Only completed runs from the configured provider count as live results"
            actions={<Badge tone="purple">Advisory only</Badge>}
          >
            <div className="grid grid-cols-1 sm:grid-cols-3 gap-4">
              <StatCard
                label="Genuine results"
                value={num(aiResults.genuine)}
                tone="ok"
                size="large"
              />
              <StatCard
                label="Unavailable"
                value={num(aiResults.unavailable)}
                tone="warn"
                size="large"
              />
              <StatCard
                label="Seeded samples excluded"
                value={num(aiResults.sampleExcluded)}
                tone="neutral"
                size="large"
              />
            </div>
            <p className="mt-4 text-xs text-slate-500">
              Per-report scores, provider details and validation history remain available in the Report Register below.
            </p>
          </Panel>

          <Panel title="Report Register" description={`${data.meta.total} reports`}>
            {data.items.length === 0 ? (
              <EmptyState title="No reports match these filters" message="Try clearing a filter to widen the search." />
            ) : (
              <>
                <Table>
                  <thead>
                    <tr>
                      <Th>Report</Th>
                      <Th>Employee</Th>
                      <Th>Task</Th>
                      <Th>Status</Th>
                      <Th>Due</Th>
                      <Th>Submitted</Th>
                      <Th>AI validation</Th>
                      <Th className="text-right">Manual review</Th>
                      <Th className="text-right">Action</Th>
                    </tr>
                  </thead>
                  <tbody>
                    {data.items.map((report) => (
                      <tr key={report.id} className="border-b border-slate-100 last:border-0">
                        <Td>
                          <p className="font-semibold text-slate-800">{report.title}</p>
                          <p className="text-[11px] text-slate-400">{report.department}</p>
                        </Td>
                        <Td>
                          <p className="text-slate-700">{report.employee}</p>
                          <p className="text-[11px] text-slate-400">{report.employee_number}</p>
                        </Td>
                        <Td className="text-slate-500 text-xs">{report.task}</Td>
                        <Td>
                          <div className="flex flex-wrap gap-1">
                            <StatusBadge status={report.status} label={report.status_label} />
                            {report.is_late ? <Badge tone="danger">Late</Badge> : null}
                          </div>
                        </Td>
                        <Td className="text-slate-500 text-xs">{shortDate(report.due_date)}</Td>
                        <Td className="text-slate-500 text-xs">
                          {shortDate(report.submitted_at ?? report.submission_date)}
                        </Td>
                        <Td>
                          {report.ai_validation_available && report.ai_validation_score !== null ? (
                            <>
                              <p className="tabular-nums font-semibold text-slate-900">
                                {pct(report.ai_validation_score)}
                              </p>
                              <div className="flex flex-wrap items-center gap-1 mt-0.5">
                                <Badge tone="purple">AI-generated</Badge>
                                {report.ai_result ? (
                                  <span className="text-[10px] text-slate-500">{report.ai_result}</span>
                                ) : null}
                              </div>
                              <p className="text-[10px] text-slate-400 mt-0.5">
                                {report.ai_validation_provider ?? 'configured provider'}
                                {report.ai_validation_generated_at
                                  ? ` · ${shortDate(report.ai_validation_generated_at)}`
                                  : ''}
                              </p>
                            </>
                          ) : (
                            <>
                              <p className="text-xs font-bold text-slate-500">{UNAVAILABLE}</p>
                              <p className="text-[10px] text-slate-400">
                                {report.ai_validation_provenance === 'sample_excluded'
                                  ? 'Seeded sample records excluded'
                                  : 'No genuine provider result recorded'}
                              </p>
                            </>
                          )}
                          <div className="flex flex-wrap gap-1 mt-1">
                            <button
                              type="button"
                              onClick={() => handleValidate(report.id)}
                              disabled={validatingId === report.id}
                              className="px-2 py-1 rounded-md text-[10px] font-bold border border-jpc-200 bg-jpc-50 text-jpc-700 hover:bg-jpc-100 disabled:opacity-50"
                            >
                              {validatingId === report.id ? 'Validating…' : 'Validate'}
                            </button>
                            <button
                              type="button"
                              onClick={() => loadDetail(report.id)}
                              className="px-2 py-1 rounded-md text-[10px] font-bold border border-slate-200 bg-white text-slate-600 hover:bg-slate-50"
                            >
                              History{report.ai_validation_history_count > 0 ? ` (${report.ai_validation_history_count})` : ''}
                            </button>
                          </div>
                        </Td>
                        <Td className="text-right tabular-nums">
                          {num(report.approvals_count)}
                          <p className="text-[10px] text-slate-400">{report.approval_status}</p>
                        </Td>
                        <Td className="text-right">
                          <button
                            type="button"
                            onClick={() => navigate(adminReportDetailPath(report.id))}
                            className="px-2 py-1 rounded-md text-[10px] font-bold border border-jpc-200 bg-jpc-50 text-jpc-700 hover:bg-jpc-100"
                          >
                            Inspect
                          </button>
                        </Td>
                      </tr>
                    ))}
                  </tbody>
                </Table>

                <div className="mt-4 space-y-2 rounded-xl border border-slate-200 bg-slate-50 px-4 py-3 text-[11px] text-slate-600">
                  <p>
                    <strong className="text-slate-800">AI-generated:</strong> scores, gaps and recommendations come only
                    from a completed request to the configured provider, grounded in the submitted report text and its
                    task criteria.
                  </p>
                  <p>
                    <strong className="text-slate-800">System-computed:</strong> status, late flag, due/submitted dates
                    and approval counts are derived from operational records and are not AI output.
                  </p>
                  <p>
                    <strong className="text-slate-800">Manual review:</strong> approval decisions remain separate from
                    advisory AI validation and are never overwritten by a validation run.
                  </p>
                  {data.items.some((r) => r.ai_validation_provenance === 'sample_excluded') ? (
                    <SampleDataNotice title="Seeded sample rows excluded">
                      Reports with only <strong>jpc.sample</strong> / <strong>development-sample</strong> validation rows
                      show {UNAVAILABLE}. Those rows are preserved for audit but never counted as live AI output.
                    </SampleDataNotice>
                  ) : null}
                </div>

                {detailId !== null ? (
                  <div className="mt-5">
                    <Panel
                      title={`AI validation details — report #${detailId}`}
                      description="Live provider output and persisted execution history"
                    >
                      {detailLoading ? (
                        <LoadingPanel label="Loading validation details" rows={2} />
                      ) : detailError || !detail ? (
                        <ErrorPanel message={detailError ?? UNAVAILABLE} />
                      ) : (
                        <div className="space-y-5">
                          {!detail.current.is_available ? (
                            <div className="rounded-xl border border-red-200 bg-red-50 px-4 py-3 text-sm font-semibold text-red-800">
                              {UNAVAILABLE}
                              <p className="mt-1 text-xs font-normal text-red-700">
                                {detail.current.message ?? 'No genuine AI validation result is available for this report.'}
                              </p>
                              <button
                                type="button"
                                onClick={() => handleValidate(detailId, true)}
                                disabled={validatingId === detailId}
                                className="mt-2 px-3 py-1.5 rounded-lg bg-red-600 text-white text-xs font-bold disabled:opacity-50"
                              >
                                {validatingId === detailId ? 'Running…' : 'Re-run with configured provider'}
                              </button>
                            </div>
                          ) : (
                            <>
                              <div className="grid grid-cols-2 md:grid-cols-4 gap-3">
                                <div className="rounded-xl bg-violet-50 border border-violet-200 p-3">
                                  <p className="text-[10px] font-bold uppercase tracking-wide text-violet-700">AI score</p>
                                  <p className="text-xl font-black text-violet-900 tabular-nums">
                                    {pct(detail.current.overall_score)}
                                  </p>
                                </div>
                                <div className="rounded-xl bg-sky-50 border border-sky-200 p-3">
                                  <p className="text-[10px] font-bold uppercase tracking-wide text-sky-700">Result</p>
                                  <p className="text-sm font-bold text-sky-900">{detail.current.result ?? '—'}</p>
                                </div>
                                <div className="rounded-xl bg-emerald-50 border border-emerald-200 p-3">
                                  <p className="text-[10px] font-bold uppercase tracking-wide text-emerald-700">Confidence</p>
                                  <p className="text-xl font-black text-emerald-900 tabular-nums">
                                    {pct(detail.current.confidence_score)}
                                  </p>
                                </div>
                                <div className="rounded-xl bg-slate-50 border border-slate-200 p-3">
                                  <p className="text-[10px] font-bold uppercase tracking-wide text-slate-500">Provider</p>
                                  <p className="text-xs font-bold text-slate-800">{detail.current.provider ?? '—'}</p>
                                  <p className="text-[10px] text-slate-500">{detail.current.model ?? '—'}</p>
                                </div>
                              </div>

                              <div className="grid md:grid-cols-3 gap-4">
                                <div>
                                  <p className="text-xs font-bold text-slate-800 mb-1">Missing requirements</p>
                                  <ul className="list-disc pl-5 space-y-1 text-xs text-slate-600">
                                    {(detail.current.missing_requirements ?? []).length === 0 ? (
                                      <li>None reported by the AI provider.</li>
                                    ) : (
                                      detail.current.missing_requirements.map((item, index) => (
                                        <li key={`missing-${index}`}>{item}</li>
                                      ))
                                    )}
                                  </ul>
                                </div>
                                <div>
                                  <p className="text-xs font-bold text-slate-800 mb-1">Observations</p>
                                  <ul className="list-disc pl-5 space-y-1 text-xs text-slate-600">
                                    {(detail.current.observations ?? []).length === 0 ? (
                                      <li>No grounded observations returned.</li>
                                    ) : (
                                      detail.current.observations.map((item, index) => (
                                        <li key={`observation-${index}`}>{item}</li>
                                      ))
                                    )}
                                  </ul>
                                </div>
                                <div>
                                  <p className="text-xs font-bold text-slate-800 mb-1">Recommendations</p>
                                  <ul className="list-disc pl-5 space-y-1 text-xs text-slate-600">
                                    {(detail.current.recommendations ?? []).length === 0 ? (
                                      <li>No recommendations returned.</li>
                                    ) : (
                                      detail.current.recommendations.map((item, index) => (
                                        <li key={`recommendation-${index}`}>{item}</li>
                                      ))
                                    )}
                                  </ul>
                                </div>
                              </div>
                            </>
                          )}

                          <div>
                            <p className="text-xs font-bold text-slate-800 mb-2">Validation history</p>
                            <Table>
                              <thead>
                                <tr>
                                  <Th>Generated</Th>
                                  <Th>Provider / model</Th>
                                  <Th>Provenance</Th>
                                  <Th>Score</Th>
                                  <Th>Result</Th>
                                </tr>
                              </thead>
                              <tbody>
                                {(detail.history ?? []).map((row) => (
                                  <tr key={row.id} className="border-b border-slate-100 last:border-0">
                                    <Td className="text-xs text-slate-500">{shortDate(row.generated_at)}</Td>
                                    <Td className="text-xs text-slate-600">
                                      {row.provider ?? '—'} / {row.model ?? '—'}
                                    </Td>
                                    <Td>
                                      {row.provenance === 'ai_generated' ? (
                                        <Badge tone="purple">AI-generated</Badge>
                                      ) : (
                                        <Badge tone="warn">Sample excluded</Badge>
                                      )}
                                    </Td>
                                    <Td className="text-xs tabular-nums">{pct(row.overall_score)}</Td>
                                    <Td className="text-xs text-slate-600">{row.result ?? '—'}</Td>
                                  </tr>
                                ))}
                              </tbody>
                            </Table>
                          </div>

                          <p className="text-[10px] text-slate-500">{detail.current.disclaimer}</p>
                        </div>
                      )}
                    </Panel>
                  </div>
                ) : null}

                <Pagination meta={data.meta} onPageChange={setPage} />
              </>
            )}
          </Panel>
        </div>
      )}
    </AdminPage>
  )
}
