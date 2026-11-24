import { render, screen } from '@testing-library/react'
import { describe, expect, it } from 'vitest'
import { AiMarkdown } from './AiMarkdown'

describe('AiMarkdown', () => {
  it('renders headings, bold, emphasis and paragraphs instead of raw Markdown', () => {
    render(
      <AiMarkdown
        content={'# Monthly Summary\n\nThis is **important** and *emphasised* text.'}
      />,
    )

    expect(screen.getByRole('heading', { level: 1, name: 'Monthly Summary' })).toBeInTheDocument()
    expect(screen.getByText('important').tagName).toBe('STRONG')
    expect(screen.getByText('emphasised').tagName).toBe('EM')
    expect(screen.queryByText('**important**')).not.toBeInTheDocument()
    expect(screen.queryByText('# Monthly Summary')).not.toBeInTheDocument()
  })

  it('renders bullet and numbered lists as real lists', () => {
    render(
      <AiMarkdown
        content={'## Recommendations\n\n- Review the report\n- Verify the figures\n\n1. Draft the summary\n2. Submit for review'}
      />,
    )

    expect(screen.getByRole('heading', { level: 2, name: 'Recommendations' })).toBeInTheDocument()

    const lists = screen.getAllByRole('list')
    const bullets = lists.find((list) => list.tagName === 'UL')
    const numbered = lists.find((list) => list.tagName === 'OL')
    expect(bullets).toBeTruthy()
    expect(numbered).toBeTruthy()
    expect(screen.getByText('Review the report').closest('li')).toBeTruthy()
    expect(screen.getByText('Verify the figures').closest('li')).toBeTruthy()
    expect(screen.getByText('Draft the summary').closest('li')).toBeTruthy()
  })

  it('renders GFM tables and code blocks', () => {
    render(
      <AiMarkdown
        content={'| Metric | Value |\n| --- | --- |\n| Completed tasks | 4 |\n\n```js\nconst total = 4\n```'}
      />,
    )

    expect(screen.getByRole('table')).toBeInTheDocument()
    expect(screen.getByRole('columnheader', { name: 'Metric' })).toBeInTheDocument()
    expect(screen.getByText('Completed tasks').closest('td')).toBeTruthy()

    const code = screen.getByText('const total = 4')
    expect(code.tagName).toBe('CODE')
    expect(code.closest('pre')).toBeTruthy()
  })

  it('renders inline code and blockquotes for notices', () => {
    render(
      <AiMarkdown
        content={'Use `progress_percentage` when checking state.\n\n> **Safety notice:** verify before taking action.'}
      />,
    )

    expect(screen.getByText('progress_percentage').tagName).toBe('CODE')
    const quote = screen.getByText('Safety notice:').closest('blockquote')
    expect(quote).toBeTruthy()
    expect(screen.getByText('Safety notice:').tagName).toBe('STRONG')
  })

  it('preserves single line breaks in plain text responses', () => {
    render(<AiMarkdown content={'Employee: Juan Dela Cruz\nRole: Faculty\nStatus: Submitted'} />)

    const paragraph = screen.getByText(/Employee: Juan Dela Cruz/)
    expect(paragraph.textContent).toContain('\n')
  })

  it('never executes raw HTML or unsafe links', () => {
    render(
      <AiMarkdown
        content={'<script>window.__xss = true</script>\n\n[unsafe](javascript:alert(1))\n\n<img src=x onerror="alert(1)">'}
      />,
    )

    expect(document.querySelector('script')).toBeNull()
    expect(document.querySelector('img')).toBeNull()
    expect((window as unknown as { __xss?: boolean }).__xss).toBeUndefined()
    expect(screen.queryByText(/<script>/)).not.toBeInTheDocument()
    expect(screen.queryByText(/<img/)).not.toBeInTheDocument()

    const link = screen.queryByRole('link', { name: 'unsafe' })
    if (link) expect(link.getAttribute('href') ?? '').not.toContain('javascript:')
  })

  it('strips the legacy advisory footer but keeps the response body', () => {
    render(
      <AiMarkdown
        content={'**Summary**\n\nThe work is complete.\n\n---\n_AI-generated advisory response (Phase B). Internal note._'}
      />,
    )

    expect(screen.getByText('Summary').tagName).toBe('STRONG')
    expect(screen.getByText('The work is complete.')).toBeInTheDocument()
    expect(screen.queryByText(/Phase B/)).not.toBeInTheDocument()
  })
})
