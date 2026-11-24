import { AiMarkdown } from './AiMarkdown'
import { JpcAideLogo, JPC_AIDE_NAME } from './JpcAideLogo'

interface AiChatMessageProps {
  message: {
    role: string
    content: string
    tool_results?: any[]
  }
}

export function AiChatMessage({ message }: AiChatMessageProps) {
  // Do not render internal system/tool messages
  if (message.role === 'system' || message.role === 'tool') {
    return null
  }

  const isUser = message.role === 'user'

  return (
    <div className={`flex w-full my-4 ${isUser ? 'justify-end' : 'justify-start'}`}>
      <div
        className={`min-w-0 max-w-[80%] rounded-lg p-4 text-sm shadow ${
          isUser
            ? 'bg-blue-600 text-white rounded-br-none'
            : 'bg-white text-gray-800 border rounded-bl-none'
        }`}
      >
        {!isUser && (
          <div className="mb-2 flex items-center gap-1.5 text-[10px] font-semibold uppercase tracking-wide text-indigo-700">
            <JpcAideLogo size={12} />
            <span>{JPC_AIDE_NAME}</span>
            <span className="rounded-full bg-indigo-50 px-1.5 py-0.5 text-[10px] font-bold normal-case text-indigo-600">AI-generated</span>
          </div>
        )}
        {isUser ? (
          <div className="whitespace-pre-wrap break-words font-sans">{message.content}</div>
        ) : (
          <AiMarkdown content={message.content} />
        )}
      </div>
    </div>
  )
}
