import type {
  AiProgressAssessment,
  AssessmentHistoryEntry,
  RequirementAssessmentRow,
} from '../../types/task'

interface Props {
  assessment: AiProgressAssessment | null
  loading?: boolean
}

const STATUS_LABELS: Record<string, string> = {
  completed: 'Completed',
  partially_completed: 'Partially Completed',
  needs_revision: 'Needs Revision',
  unable_to_verify: 'Unable to Verify',
  not_started: 'Not Started',
  no_evidence: 'No Evidence Submitted',
}

function statusLabel(status: string): string {
  return STATUS_LABELS[status] ?? status.replace(/_/g, ' ')
}

function percent(value: number | null | undefined): string {
  const n = Number(value ?? 0)
  return `${Number.isFinite(n) ? n.toFixed(1) : '0.0'}%`
}

function formatDateTime(value: string | null | undefined): string {
  if (!value) {
    return '—'
  }
  const date = new Date(value)
  return Number.isNaN(date.getTime()) ? '—' : date.toLocaleString()
}

function RequirementRow({ row }: { row: RequirementAssessmentRow }) {
  return (
    <li className={`task-requirement task-requirement--${row.status}`}>
      <div className="task-requirement__head">
        <strong>{row.description}</strong>
        <span className={`task-requirement__status task-requirement__status--${row.status}`}>
          {statusLabel(row.status)}
        </span>
      </div>
      <p className="task-requirement__meta">
        Weight {percent(row.weight)} · Contribution {percent(row.contribution)}
        {row.validated_at ? ` · Validated ${formatDateTime(row.validated_at)}` : ''}
      </p>
      {row.evidence_reference ? (
        <p className="task-requirement__evidence">
          <strong>Evidence:</strong> {row.evidence_reference}
        </p>
      ) : null}
      {row.ai_explanation ? (
        <p className="task-requirement__explanation">
          <strong>AI explanation:</strong> {row.ai_explanation}
        </p>
      ) : null}
    </li>
  )
}

function HistoryRow({ entry }: { entry: AssessmentHistoryEntry }) {
  return (
    <li className="task-assessment-history__item">
      <span>
        {percent(entry.previous_progress)} → <strong>{percent(entry.calculated_progress)}</strong>
      </span>
      <span className="task-assessment-history__meta">
        {statusLabel(entry.status)} · {entry.trigger.replace(/_/g, ' ')} ·{' '}
        {formatDateTime(entry.assessed_at)}
        {entry.reviewer_confirmation ? ` · Reviewer: ${entry.reviewer_confirmation}` : ''}
      </span>
      {entry.explanation ? (
        <span className="task-assessment-history__explanation">{entry.explanation}</span>
      ) : null}
    </li>
  )
}

/**
 * Read-only AI Progress Assessment.
 *
 * The verified percentage comes exclusively from the backend; nothing in this
 * component can write progress. Employees may read the requirement findings and
 * submit new reports/evidence, which trigger a fresh server-side assessment.
 */
export function TaskRequirementAssessment({ assessment, loading = false }: Props) {
  if (loading) {
    return <p className="page-state">Loading AI progress assessment…</p>
  }

  if (!assessment) {
    return (
      <p className="page-state">
        No AI progress assessment yet. Submit a report or supporting evidence to have
        requirements validated automatically.
      </p>
    )
  }

  const groups: Array<{ key: string; title: string; statuses: string[] }> = [
    { key: 'completed', title: 'Completed requirements', statuses: ['completed'] },
    {
      key: 'partial',
      title: 'Partially completed requirements',
      statuses: ['partially_completed'],
    },
    {
      key: 'pending',
      title: 'Requirements not yet completed',
      statuses: ['not_started', 'unable_to_verify'],
    },
    { key: 'revision', title: 'Requirements needing revision', statuses: ['needs_revision'] },
  ]

  return (
    <div className="task-assessment">
      <div className="task-assessment__summary">
        <div>
          <p className="task-assessment__label">Current Verified Progress</p>
          <p className="task-assessment__value">{percent(assessment.verified_progress)}</p>
        </div>
        <div>
          <p className="task-assessment__label">AI Validation Status</p>
          <p className="task-assessment__status">{statusLabel(assessment.status)}</p>
        </div>
        <div>
          <p className="task-assessment__label">Last Assessment</p>
          <p>{formatDateTime(assessment.last_assessed_at)}</p>
        </div>
      </div>

      <div className="task-assessment__meter" aria-hidden="true">
        <span style={{ width: `${Math.min(100, Math.max(0, assessment.verified_progress))}%` }} />
      </div>

      {assessment.ai_explanation ? (
        <p className="task-assessment__explanation">{assessment.ai_explanation}</p>
      ) : null}

      {assessment.unsupported_claims.length > 0 ? (
        <div className="task-assessment__notice">
          <strong>Unsupported claims:</strong>
          <ul>
            {assessment.unsupported_claims.map((claim, index) => (
              <li key={`${claim}-${index}`}>{claim}</li>
            ))}
          </ul>
        </div>
      ) : null}

      {assessment.next_steps.length > 0 ? (
        <div className="task-assessment__notice">
          <strong>What to complete next:</strong>
          <ul>
            {assessment.next_steps.map((step, index) => (
              <li key={`${step}-${index}`}>{step}</li>
            ))}
          </ul>
        </div>
      ) : null}

      {groups.map((group) => {
        const rows = assessment.requirements.filter((row) => group.statuses.includes(row.status))
        if (rows.length === 0) {
          return null
        }
        return (
          <section key={group.key} className="task-assessment__group">
            <h5>
              {group.title} ({rows.length})
            </h5>
            <ul className="task-requirement-list">
              {rows.map((row) => (
                <RequirementRow key={row.id} row={row} />
              ))}
            </ul>
          </section>
        )
      })}

      {assessment.history.length > 0 ? (
        <section className="task-assessment__group">
          <h5>Assessment history</h5>
          <ul className="task-assessment-history">
            {assessment.history.map((entry) => (
              <HistoryRow key={entry.id} entry={entry} />
            ))}
          </ul>
        </section>
      ) : null}

      <p className="task-assessment__disclaimer">{assessment.disclaimer}</p>
    </div>
  )
}
