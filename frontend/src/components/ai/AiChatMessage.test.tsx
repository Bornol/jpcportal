import { render, screen } from '@testing-library/react'
import { describe, expect, it } from 'vitest'
import { AiChatMessage } from './AiChatMessage'

describe('AiChatMessage', () => {
  it('renders assistant Markdown with headings, bold text and lists', () => {
    render(
      <AiChatMessage
        message={{
          role: 'assistant',
          content: '## Summary\n\n**Completed:** 4 tasks\n\n- Review report\n- Submit output',
        }}
      />,
    )

    expect(screen.getByRole('heading', { level: 2, name: 'Summary' })).toBeInTheDocument()
    expect(screen.getByText('Completed:').tagName).toBe('STRONG')
    expect(screen.getByText('Review report').closest('li')).toBeTruthy()
    expect(screen.queryByText('## Summary')).not.toBeInTheDocument()
    expect(screen.queryByText('**Completed:**')).not.toBeInTheDocument()
  })

  it('keeps user messages as literal text', () => {
    render(
      <AiChatMessage
        message={{
          role: 'user',
          content: 'Please check **task #12** and report back.',
        }}
      />,
    )

    expect(screen.getByText('Please check **task #12** and report back.')).toBeInTheDocument()
  })

  it('hides internal system and tool messages', () => {
    const { container: systemContainer } = render(
      <AiChatMessage message={{ role: 'system', content: 'internal prompt' }} />,
    )
    const { container: toolContainer } = render(
      <AiChatMessage message={{ role: 'tool', content: '{"raw":true}' }} />,
    )

    expect(systemContainer).toBeEmptyDOMElement()
    expect(toolContainer).toBeEmptyDOMElement()
  })
})
