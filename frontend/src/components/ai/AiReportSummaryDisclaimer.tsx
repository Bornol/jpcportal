import { Info } from 'lucide-react'

export const AI_REPORT_SUMMARY_DISCLAIMER_TEXT =
  "AI-generated summary for reference only. This summary is based on the employee's submitted report and may not contain all details. Review the original report and supporting documents before making any official decisions."

interface AiReportSummaryDisclaimerProps {
  className?: string
  text?: string
}

export function AiReportSummaryDisclaimer({
  className = '',
  text = AI_REPORT_SUMMARY_DISCLAIMER_TEXT,
}: AiReportSummaryDisclaimerProps) {
  return (
    <div
      role="note"
      aria-label="AI summary disclaimer"
      className={`flex items-start gap-2.5 sm:gap-3 rounded-xl border border-amber-200 bg-amber-50/90 p-3.5 sm:p-4 text-xs sm:text-sm text-amber-900 shadow-xs transition-colors ${className}`}
    >
      <Info
        className="mt-0.5 h-4 w-4 sm:h-5 sm:w-5 shrink-0 text-amber-700"
        aria-hidden="true"
      />
      <p className="leading-relaxed font-normal text-amber-900 break-words">
        {text}
      </p>
    </div>
  )
}

export default AiReportSummaryDisclaimer
