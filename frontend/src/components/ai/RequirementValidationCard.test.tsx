import { render, screen } from '@testing-library/react'
import { describe, expect, it } from 'vitest'
import { RequirementValidationCard } from './RequirementValidationCard'
import type { AiValidationData } from '../../services/aiReportService'

const validation: AiValidationData = {
  overall_score: 68,
  confidence_score: 90,
  requirement_match: 'partially_matched',
  task_alignment_score: 70,
  reference_anchor_score: 90,
  evidence_score: 50,
  explanation: 'The report needs explicit annex references.',
  result: 'warning',
  requirements: [],
  advisory_label: 'AI-Assisted Requirement Validation',
  disclaimer: 'Advisory only.',
}

describe('RequirementValidationCard', () => {
  it('renders percentage scores without multiplying values already returned as percentages', () => {
    render(<RequirementValidationCard validation={validation} />)

    expect(screen.getByText('Confidence: 90%')).toBeInTheDocument()
    expect(screen.getByText('68%')).toBeInTheDocument()
    expect(screen.getByText('70%')).toBeInTheDocument()
    expect(screen.getByText('50%')).toBeInTheDocument()
    expect(screen.queryByText('9000%')).not.toBeInTheDocument()
    expect(screen.queryByText('6800%')).not.toBeInTheDocument()
  })

  it('shows an em dash when the backend has no genuine score', () => {
    render(<RequirementValidationCard validation={{ ...validation, overall_score: null, confidence_score: null }} />)

    expect(screen.getByText('Confidence: —')).toBeInTheDocument()
    expect(screen.getByText('—')).toBeInTheDocument()
  })
})
