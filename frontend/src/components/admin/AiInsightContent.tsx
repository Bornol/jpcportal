import type { ReactNode } from 'react'

type SectionTone = 'summary' | 'observations' | 'recommendations' | 'other'

interface ParsedSection {
  key: SectionTone
  title: string
  lines: string[]
}

const BULLET_PATTERN = /^\s*[-*•]\s+(.*)$/
const NUMBER_PATTERN = /^\s*\d+[.)]\s+(.*)$/
const MARKDOWN_HEADING_PATTERN = /^\s*#{1,6}\s+(.+?)\s*$/
const BOLD_HEADING_PATTERN = /^\s*\*\*(.+?)\*\*\s*:?\s*$/
const UNDERSCORE_HEADING_PATTERN = /^\s*__(.+?)__\s*:?\s*$/
const KNOWN_HEADING_PATTERN =
  /^(executive summary|summary|overview|key observations|observations|key findings|findings|actionable recommendations|recommendations|next steps)\s*:?\s*$/i

function classifyTitle(title: string): SectionTone {
  const normalised = title.toLowerCase()

  if (normalised.includes('summary') || normalised.includes('overview')) return 'summary'
  if (normalised.includes('observation') || normalised.includes('finding')) return 'observations'
  if (normalised.includes('recommend') || normalised.includes('next step')) return 'recommendations'

  return 'other'
}

function cleanHeading(line: string): string | null {
  const markdown = line.match(MARKDOWN_HEADING_PATTERN)
  if (markdown) return markdown[1].replace(/\*\*/g, '').trim()

  const bold = line.match(BOLD_HEADING_PATTERN)
  if (bold) return bold[1].replace(/[*_]/g, '').trim()

  const underscore = line.match(UNDERSCORE_HEADING_PATTERN)
  if (underscore) return underscore[1].replace(/[*_]/g, '').trim()

  if (KNOWN_HEADING_PATTERN.test(line)) return line.replace(/:$/, '').trim()

  return null
}

function stripListMarker(line: string): string {
  const bullet = line.match(BULLET_PATTERN)
  if (bullet) return bullet[1].trim()

  const numbered = line.match(NUMBER_PATTERN)
  if (numbered) return numbered[1].trim()

  return line.trim()
}

/**
 * Convert the stored AI response into labelled sections without changing the
 * underlying text. Markdown emphasis is preserved as inline <strong> so key
 * terms stay bold at weight 600, while visible markers such as "**" and "-"
 * are removed by the renderer.
 */
export function parseAiInsight(content: string): ParsedSection[] {
  const lines = content.replace(/\r\n/g, '\n').split('\n')
  const sections: ParsedSection[] = []
  let current: ParsedSection | null = null

  for (const rawLine of lines) {
    const line = rawLine.replace(/\s+$/, '')
    const heading = cleanHeading(line)

    if (heading !== null) {
      current = { key: classifyTitle(heading), title: heading, lines: [] }
      sections.push(current)
      continue
    }

    if (current === null) {
      if (line.trim() === '') continue
      current = { key: 'summary', title: 'Executive Summary', lines: [] }
      sections.push(current)
    }

    current.lines.push(line)
  }

  return sections.filter((section) => section.lines.some((line) => line.trim() !== ''))
}

function renderInline(text: string): ReactNode[] {
  return text
    .split(/(\*\*[^*]+\*\*|__[^_]+__)/g)
    .filter((part) => part !== '')
    .map((part, index) => {
      const bold = part.match(/^(?:\*\*|__)(.+?)(?:\*\*|__)$/)
      if (bold) {
        return (
          <strong key={index} className="font-semibold text-slate-900">
            {bold[1]}
          </strong>
        )
      }

      return <span key={index}>{part.replace(/[*_`]/g, '')}</span>
    })
}

const TONE_STYLES: Record<
  SectionTone,
  { wrapper: string; heading: string; list: string; marker: string }
> = {
  summary: {
    wrapper: 'border-blue-100 bg-blue-50/70',
    heading: 'text-blue-900',
    list: 'marker:text-blue-500',
    marker: 'text-blue-700',
  },
  observations: {
    wrapper: 'border-emerald-100 bg-emerald-50/70',
    heading: 'text-emerald-900',
    list: 'marker:text-emerald-500',
    marker: 'text-emerald-700',
  },
  recommendations: {
    wrapper: 'border-violet-100 bg-violet-50/70',
    heading: 'text-violet-900',
    list: 'marker:text-violet-500',
    marker: 'text-violet-700',
  },
  other: {
    wrapper: 'border-slate-200 bg-slate-50',
    heading: 'text-slate-900',
    list: 'marker:text-slate-500',
    marker: 'text-slate-700',
  },
}

export default function AiInsightContent({ content }: { content: string }) {
  const sections = parseAiInsight(content)

  if (sections.length === 0) return null

  return (
    <div className="space-y-4 font-normal">
      {sections.map((section, sectionIndex) => {
        const tone = TONE_STYLES[section.key]
        const bodyLines = section.lines
          .map((line) => line.trim())
          .filter((line) => line !== '')

        return (
          <section
            key={`${section.title}-${sectionIndex}`}
            className={`min-w-0 rounded-2xl border p-4 sm:p-5 ${tone.wrapper}`}
          >
            <h4 className={`text-[16px] font-semibold leading-snug ${tone.heading}`}>
              {section.title}
            </h4>

            {section.key === 'summary' ? (
              <div className="mt-3 space-y-3 text-[15px] font-normal leading-[1.6] text-slate-700">
                {bodyLines.map((line, index) => (
                  <p key={index} className="break-words [overflow-wrap:anywhere]">
                    {renderInline(line)}
                  </p>
                ))}
              </div>
            ) : section.key === 'observations' ? (
              <ul className={`mt-3 list-disc space-y-2 pl-5 text-[15px] font-normal leading-[1.6] text-slate-700 ${tone.list}`}>
                {bodyLines.map((line, index) => (
                  <li key={index} className="break-words pl-1 [overflow-wrap:anywhere]">
                    {renderInline(stripListMarker(line))}
                  </li>
                ))}
              </ul>
            ) : section.key === 'recommendations' ? (
              <ol className={`mt-3 list-decimal space-y-2 pl-5 text-[15px] font-normal leading-[1.6] text-slate-700 ${tone.list}`}>
                {bodyLines.map((line, index) => (
                  <li key={index} className="break-words pl-1 [overflow-wrap:anywhere]">
                    {renderInline(stripListMarker(line))}
                  </li>
                ))}
              </ol>
            ) : (
              <ul className={`mt-3 list-disc space-y-2 pl-5 text-[15px] font-normal leading-[1.6] text-slate-700 ${tone.list}`}>
                {bodyLines.map((line, index) => (
                  <li key={index} className="break-words pl-1 [overflow-wrap:anywhere]">
                    {renderInline(stripListMarker(line))}
                  </li>
                ))}
              </ul>
            )}
          </section>
        )
      })}
    </div>
  )
}
