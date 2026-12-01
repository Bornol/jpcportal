import { render, screen, within } from '@testing-library/react'
import { describe, expect, it } from 'vitest'
import AiInsightContent, { parseAiInsight } from './AiInsightContent'

const CONTENT = `**Executive Summary**  
Completion is **healthy** overall, with a small overdue backlog.

**Key Observations**  
- Overall completion is low at 34.8%.
- HR reached 100% completion.
- EDU carries the largest overdue count.

**Actionable Recommendations**  
1. **Review overdue items** with department heads.
2. Rebalance workload across departments.
3. Confirm report follow-through.
`

describe('AiInsightContent', () => {
  it('parses the three AI sections without changing the text', () => {
    const sections = parseAiInsight(CONTENT)

    expect(sections.map((section) => section.key)).toEqual([
      'summary',
      'observations',
      'recommendations',
    ])
    expect(sections[0].title).toBe('Executive Summary')
    expect(sections[1].title).toBe('Key Observations')
    expect(sections[2].title).toBe('Actionable Recommendations')
  })

  it('renders headings and lists without visible Markdown characters', () => {
    const { container } = render(<AiInsightContent content={CONTENT} />)

    expect(screen.getByRole('heading', { name: 'Executive Summary' })).toBeInTheDocument()
    expect(screen.getByRole('heading', { name: 'Key Observations' })).toBeInTheDocument()
    expect(screen.getByRole('heading', { name: 'Actionable Recommendations' })).toBeInTheDocument()

    expect(container.textContent).not.toContain('**')
    expect(container.textContent).not.toContain('- Overall')
    expect(container.textContent).not.toContain('1. Review')

    const lists = screen.getAllByRole('list')
    expect(lists).toHaveLength(2)
    expect(within(lists[0]).getAllByRole('listitem')).toHaveLength(3)
    expect(screen.getByText('Overall completion is low at 34.8%.')).toBeInTheDocument()

    const recommendations = lists[1]
    expect(within(recommendations).getAllByRole('listitem')).toHaveLength(3)
    expect(within(recommendations).getByText('Review overdue items')).toBeInTheDocument()
  })

  it('promotes inline emphasis to font-weight 600 without printing asterisks', () => {
    render(<AiInsightContent content={CONTENT} />)

    const keyword = screen.getByText('healthy')
    expect(keyword.tagName).toBe('STRONG')
    expect(keyword).toHaveClass('font-semibold')

    const recommendationKeyword = screen.getByText('Review overdue items')
    expect(recommendationKeyword.tagName).toBe('STRONG')
  })
})
