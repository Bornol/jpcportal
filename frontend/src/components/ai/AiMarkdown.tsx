import ReactMarkdown, { type Components } from 'react-markdown'
import rehypeSanitize from 'rehype-sanitize'
import remarkGfm from 'remark-gfm'
import { stripLegacyAdvisoryMetadata } from '../../utils/ai/formatAssistantContent'

interface AiMarkdownProps {
  /** Raw assistant text. Markdown is rendered, raw HTML is never executed. */
  content: string | null | undefined
  className?: string
}

/**
 * Safe Markdown renderer for JPC AIDE responses.
 *
 * - react-markdown builds React elements, so AI text is never injected as HTML.
 * - rehype-sanitize applies the GitHub-flavoured allow-list on top of that.
 * - remark-gfm adds tables, task lists, strikethrough and autolinks.
 *
 * The `.ai-markdown` styles in index.css keep typography, spacing and overflow
 * consistent in the floating assistant and the full-page chat views.
 */
const components: Components = {
  a({ href, children, title }) {
    return (
      <a href={href} title={title} target="_blank" rel="noopener noreferrer">
        {children}
      </a>
    )
  },
  table({ children }) {
    return (
      <div className="ai-markdown__table-wrap">
        <table>{children}</table>
      </div>
    )
  },
}

export function AiMarkdown({ content, className }: AiMarkdownProps) {
  const markdown = stripLegacyAdvisoryMetadata(content).trim()

  if (!markdown) return null

  return (
    <div className={className ? `ai-markdown ${className}` : 'ai-markdown'}>
      <ReactMarkdown
        remarkPlugins={[remarkGfm]}
        rehypePlugins={[rehypeSanitize]}
        components={components}
        skipHtml
      >
        {markdown}
      </ReactMarkdown>
    </div>
  )
}
