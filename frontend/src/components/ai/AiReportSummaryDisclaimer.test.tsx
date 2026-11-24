import { render, screen } from '@testing-library/react'
import { describe, expect, it } from 'vitest'
import {
  AiReportSummaryDisclaimer,
  AI_REPORT_SUMMARY_DISCLAIMER_TEXT,
} from './AiReportSummaryDisclaimer'

describe('AiReportSummaryDisclaimer', () => {
  it('renders the exact professional disclaimer text required by policy', () => {
    render(<AiReportSummaryDisclaimer />)

    const expectedNotice =
      "AI-generated summary for reference only. This summary is based on the employee's submitted report and may not contain all details. Review the original report and supporting documents before making any official decisions."

    expect(screen.getByText(expectedNotice)).toBeInTheDocument()
    expect(AI_REPORT_SUMMARY_DISCLAIMER_TEXT).toBe(expectedNotice)
  })

  it('renders with accessible role, informational/warning icon and subtle banner styles', () => {
    const { container } = render(<AiReportSummaryDisclaimer className="custom-class" />)

    const banner = screen.getByRole('note')
    expect(banner).toBeInTheDocument()
    expect(banner).toHaveAttribute('aria-label', 'AI summary disclaimer')
    expect(banner.className).toContain('border-amber-200')
    expect(banner.className).toContain('bg-amber-50/90')
    expect(banner.className).toContain('text-amber-900')
    expect(banner.className).toContain('custom-class')

    // Verifies icon is present
    const svgIcon = container.querySelector('svg')
    expect(svgIcon).toBeTruthy()
    expect(svgIcon?.getAttribute('aria-hidden')).toBe('true')
  })

  it('supports custom text when explicitly supplied', () => {
    render(<AiReportSummaryDisclaimer text="Custom advisory notice." />)
    expect(screen.getByText('Custom advisory notice.')).toBeInTheDocument()
  })
})
