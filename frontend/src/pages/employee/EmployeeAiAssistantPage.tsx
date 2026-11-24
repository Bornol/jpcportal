import { useCallback, useEffect, useMemo, useRef, useState } from 'react'
import { useNavigate } from 'react-router-dom'
import { useAuth } from '../../auth/useAuth'
import { PATHS } from '../../routes/paths'
import { AiMarkdown } from '../../components/ai/AiMarkdown'
import { AiChatAttachmentTray, type PendingChatAttachment, type PendingChatLink } from '../../components/ai/AiChatAttachmentTray'
import { getApiErrorMessage } from '../../utils/apiError'
import {
  AI_DOCUMENT_ACCEPT,
  AI_IMAGE_ACCEPT,
  AI_SPREADSHEET_ACCEPT,
  attachmentStatusClass,
  attachmentStatusLabel,
  describeAttachmentType,
  formatFileSize,
  isSafeHttpUrl,
  linkHostname,
  validateChatAttachment,
} from '../../utils/aiAttachments'
import { JpcAideLogo, JPC_AIDE_NAME, JPC_AIDE_TAGLINE } from '../../components/ai/JpcAideLogo'
import {
  AI_LANGUAGE_OPTIONS,
  getAiLanguagePreference,
  updateAiLanguagePreference,
  type AiLanguagePreference,
} from '../../api/ai/aiLanguagePreferenceApi'
import {
  employeeAiAssistantService,
  setSummaryTransfer,
  type EmployeeAiAttachment,
  type EmployeeAiConversation,
  type EmployeeAiMessage,
  type EmployeeAiSavedSummary,
  type EmployeeAiUsageStatus,
} from '../../services/employeeAiAssistantService'

type Notice = { type: 'success' | 'error' | 'info'; message: string } | null

function formatDate(value?: string | null): string {
  if (!value) return '—'
  const d = new Date(value)
  if (Number.isNaN(d.getTime())) return '—'
  return d.toLocaleString(undefined, { month: 'short', day: 'numeric', year: 'numeric', hour: 'numeric', minute: '2-digit' })
}

function shortDate(value?: string | null): string {
  if (!value) return ''
  const d = new Date(value)
  if (Number.isNaN(d.getTime())) return ''
  return d.toLocaleDateString(undefined, { month: 'short', day: 'numeric' })
}

function isSummaryLike(content: string): boolean {
  return /summary|accomplish|completed tasks|challenges encountered|next plans|next steps|##|recommendations/i.test(content)
}

/** Render plain user text with safe, clickable http(s) links only. */
function linkifyText(text: string) {
  return text.split(/(https?:\/\/[^\s<]+)/g).map((part, index) => {
    if (/^https?:\/\//i.test(part) && isSafeHttpUrl(part)) {
      return (
        <a
          key={`${part}-${index}`}
          href={part}
          target="_blank"
          rel="noopener noreferrer nofollow"
          className="underline decoration-blue-200 underline-offset-2 hover:decoration-white"
        >
          {part}
        </a>
      )
    }

    return <span key={`text-${index}`}>{part}</span>
  })
}

function MessageAttachmentList({
  attachments,
  isUser,
  onDownload,
}: {
  attachments: EmployeeAiAttachment[]
  isUser: boolean
  onDownload: (attachment: EmployeeAiAttachment) => void
}) {
  if (attachments.length === 0) return null

  return (
    <div className="mt-2 space-y-2">
      {attachments.map((attachment) => {
        const isLink = Boolean(attachment.url)
        const status = attachmentStatusLabel(attachment.processing_status)
        const statusClass = isUser ? 'text-blue-100' : attachmentStatusClass(attachment.processing_status)

        return (
          <div
            key={attachment.id}
            className={`rounded-xl border p-2.5 text-left ${isUser ? 'border-blue-300/60 bg-blue-700/40' : 'border-slate-200 bg-slate-50'}`}
          >
            <div className="flex items-start gap-2">
              <span className="mt-0.5 text-base" aria-hidden="true">{isLink ? '🔗' : '📎'}</span>
              <div className="min-w-0 flex-1">
                <p className="truncate text-sm font-semibold" title={attachment.original_filename}>
                  {attachment.original_filename}
                </p>
                {isLink && attachment.url ? (
                  <>
                    <a
                      href={attachment.url}
                      target="_blank"
                      rel="noopener noreferrer nofollow"
                      className={`mt-0.5 block truncate text-xs underline ${isUser ? 'text-blue-100' : 'text-blue-700'}`}
                    >
                      {linkHostname(attachment.url)} ↗
                    </a>
                    <p className={`truncate text-[11px] ${isUser ? 'text-blue-200' : 'text-slate-500'}`} title={attachment.url}>
                      External link · not fetched or verified by JPC AIDE
                    </p>
                  </>
                ) : (
                  <p className={`text-[11px] ${isUser ? 'text-blue-100' : 'text-slate-500'}`}>
                    {describeAttachmentType(attachment.original_filename)}
                    {attachment.file_size ? ` · ${formatFileSize(attachment.file_size)}` : ''}
                  </p>
                )}
                <p className={`mt-0.5 text-[11px] font-medium ${statusClass}`}>
                  {status}
                  {attachment.processing_error ? ` — ${attachment.processing_error}` : ''}
                </p>
                {attachment.download_url ? (
                  <button
                    type="button"
                    onClick={() => onDownload(attachment)}
                    className={`mt-1 text-[11px] font-semibold underline ${isUser ? 'text-white' : 'text-blue-700 hover:text-blue-800'}`}
                  >
                    Download
                  </button>
                ) : null}
              </div>
            </div>
          </div>
        )
      })}
    </div>
  )
}

function TypingIndicator() {
  return (
    <div className="flex items-center gap-2 px-4 py-3 text-sm text-slate-500">
      <JpcAideLogo size={18} className="shrink-0" />
      <span className="flex gap-1">
        <span className="h-2 w-2 animate-bounce rounded-full bg-indigo-400 [animation-delay:0ms]" />
        <span className="h-2 w-2 animate-bounce rounded-full bg-purple-400 [animation-delay:150ms]" />
        <span className="h-2 w-2 animate-bounce rounded-full bg-blue-400 [animation-delay:300ms]" />
      </span>
      {JPC_AIDE_NAME} is responding...
    </div>
  )
}

function SummaryCard({
  summary,
  onUseInReport,
  onCopy,
  onDelete,
}: {
  summary: EmployeeAiSavedSummary
  onUseInReport: (s: EmployeeAiSavedSummary) => void
  onCopy: (text: string) => void
  onDelete?: (s: EmployeeAiSavedSummary) => void
}) {
  return (
    <div className="rounded-xl border border-indigo-100 bg-white p-4 shadow-sm">
      <div className="flex flex-wrap items-start justify-between gap-3">
        <div>
          <div className="flex items-center gap-2">
            <JpcAideLogo size={16} />
            <h4 className="text-sm font-semibold text-slate-900">{summary.title || 'Saved Summary'}</h4>
          </div>
          <p className="mt-0.5 text-xs text-slate-500">
            {JPC_AIDE_NAME} · {(summary.summary_type || 'summary').replace(/_/g, ' ')} · {formatDate(summary.created_at)}
          </p>
        </div>
        <div className="flex flex-wrap gap-2">
          <button type="button" onClick={() => onCopy(summary.summary_content)} className="rounded-lg border border-slate-200 px-3 py-1.5 text-xs font-medium text-slate-700 hover:bg-slate-50">Copy</button>
          <button type="button" onClick={() => onUseInReport(summary)} className="rounded-lg bg-blue-600 px-3 py-1.5 text-xs font-medium text-white hover:bg-blue-700">Use in Report</button>
          {onDelete ? <button type="button" onClick={() => onDelete(summary)} className="rounded-lg border border-red-200 px-3 py-1.5 text-xs font-medium text-red-600 hover:bg-red-50">Delete</button> : null}
        </div>
      </div>
      <div className="mt-3 max-h-64 overflow-auto rounded-lg bg-slate-50 p-3">
        <AiMarkdown content={summary.summary_content} />
      </div>
    </div>
  )
}

export default function EmployeeAiAssistantPage() {
  const navigate = useNavigate()
  const { user } = useAuth()
  const employeeName = user?.name?.trim() || 'Employee'
  const [conversations, setConversations] = useState<EmployeeAiConversation[]>([])
  const [savedSummaries, setSavedSummaries] = useState<EmployeeAiSavedSummary[]>([])
  const [selectedConversationId, setSelectedConversationId] = useState<number | null>(null)
  const [messages, setMessages] = useState<EmployeeAiMessage[]>([])
  const [input, setInput] = useState('')
  const [pendingFiles, setPendingFiles] = useState<PendingChatAttachment[]>([])
  const [pendingLinks, setPendingLinks] = useState<PendingChatLink[]>([])
  const [attachmentMenuOpen, setAttachmentMenuOpen] = useState(false)
  const [showLinkInput, setShowLinkInput] = useState(false)
  const [linkInput, setLinkInput] = useState('')
  const [linkInputError, setLinkInputError] = useState('')
  const [dragActive, setDragActive] = useState(false)
  const [search, setSearch] = useState('')
  const [loadingConversations, setLoadingConversations] = useState(false)
  const [loadingMessages, setLoadingMessages] = useState(false)
  const [loadingSummaries, setLoadingSummaries] = useState(false)
  const [sending, setSending] = useState(false)
  const [notice, setNotice] = useState<Notice>(null)
  const [showHistory, setShowHistory] = useState(true)
  const [renameTarget, setRenameTarget] = useState<EmployeeAiConversation | null>(null)
  const [renameValue, setRenameValue] = useState('')
  const [deleteTarget, setDeleteTarget] = useState<EmployeeAiConversation | null>(null)
  const [saveTarget, setSaveTarget] = useState<EmployeeAiMessage | null>(null)
  const [saveTitle, setSaveTitle] = useState('')
  const [saveType, setSaveType] = useState('accomplishment')
  const [savingSummary, setSavingSummary] = useState(false)
  const [languagePreference, setLanguagePreference] = useState<AiLanguagePreference>('auto')
  const [savingLanguage, setSavingLanguage] = useState(false)
  const [usage, setUsage] = useState<EmployeeAiUsageStatus | null>(null)
  const messagesEndRef = useRef<HTMLDivElement>(null)
  const documentInputRef = useRef<HTMLInputElement>(null)
  const imageInputRef = useRef<HTMLInputElement>(null)
  const spreadsheetInputRef = useRef<HTMLInputElement>(null)

  const loadUsage = useCallback(async () => {
    try {
      const data = await employeeAiAssistantService.getUsage()
      if (data) setUsage(data)
    } catch {
      // Ignore background usage check error
    }
  }, [])

  const selectedConversation = useMemo(
    () => conversations.find((c) => Number(c.id) === selectedConversationId) ?? null,
    [conversations, selectedConversationId],
  )

  const scrollToBottom = () => messagesEndRef.current?.scrollIntoView({ behavior: 'smooth' })

  useEffect(() => { scrollToBottom() }, [messages, sending])

  const loadConversations = useCallback(async (q = '') => {
    setLoadingConversations(true)
    try {
      const result = await employeeAiAssistantService.listConversations({ q: q || undefined, per_page: 50 })
      const items = Array.isArray(result.data) ? result.data : []
      setConversations(items)
    } catch (e) {
      setNotice({ type: 'error', message: getApiErrorMessage(e, 'Failed to load conversation history.') })
    } finally {
      setLoadingConversations(false)
    }
  }, [])

  const loadSummaries = useCallback(async (conversationId?: number | null) => {
    setLoadingSummaries(true)
    try {
      const items = await employeeAiAssistantService.listSummaries(conversationId ?? undefined)
      setSavedSummaries(Array.isArray(items) ? items : [])
    } catch (e) {
      setNotice({ type: 'error', message: getApiErrorMessage(e, 'Failed to load saved summaries.') })
    } finally {
      setLoadingSummaries(false)
    }
  }, [])

  const loadMessages = useCallback(async (conversationId: number) => {
    setLoadingMessages(true)
    try {
      const items = await employeeAiAssistantService.getMessages(conversationId)
      setMessages(Array.isArray(items) ? items : [])
    } catch (e) {
      setNotice({ type: 'error', message: getApiErrorMessage(e, 'Failed to load conversation messages.') })
      setMessages([])
    } finally {
      setLoadingMessages(false)
    }
  }, [])

  useEffect(() => { void loadConversations() }, [loadConversations])
  useEffect(() => { void loadSummaries(selectedConversationId) }, [loadSummaries, selectedConversationId])
  useEffect(() => { void loadUsage() }, [loadUsage])
  useEffect(() => {
    let cancelled = false
    void (async () => {
      try {
        const pref = await getAiLanguagePreference()
        if (!cancelled && pref?.ai_language_preference) {
          setLanguagePreference(pref.ai_language_preference)
        }
      } catch {
        // Default to auto-detect when preference cannot be loaded.
      }
    })()
    return () => { cancelled = true }
  }, [])

  useEffect(() => {
    if (selectedConversationId) {
      void loadMessages(selectedConversationId)
    } else {
      setMessages([])
    }
  }, [selectedConversationId, loadMessages])

  const handleSearch = (e: React.FormEvent) => {
    e.preventDefault()
    void loadConversations(search)
  }

  const handleNewChat = async () => {
    setNotice(null)
    try {
      const conv = await employeeAiAssistantService.createConversation('New Chat')
      setConversations((prev) => [conv, ...prev.filter((c) => String(c.id) !== String(conv.id))])
      setSelectedConversationId(Number(conv.id))
      setMessages([])
      setInput('')
      clearPendingAttachments()
    } catch (e) {
      setNotice({ type: 'error', message: getApiErrorMessage(e, 'Failed to start a new chat.') })
    }
  }

  const addPendingFiles = (fileList: FileList | File[] | null) => {
    if (!fileList) return

    const incoming = Array.from(fileList)
    if (incoming.length === 0) return

    const next = [...pendingFiles]
    const errors: string[] = []

    for (const file of incoming) {
      const error = validateChatAttachment(file, next.length)

      if (error) {
        errors.push(error)
        continue
      }

      next.push({
        id: `pending-${Date.now()}-${Math.random().toString(36).slice(2, 8)}`,
        file,
        previewUrl: file.type.startsWith('image/') ? URL.createObjectURL(file) : undefined,
        status: 'ready',
      })
    }

    setPendingFiles(next)

    if (errors.length > 0) {
      setNotice({ type: 'error', message: errors.join(' ') })
    }
  }

  const removePendingFile = (id: string) => {
    setPendingFiles((previous) => {
      const target = previous.find((item) => item.id === id)
      if (target?.previewUrl) URL.revokeObjectURL(target.previewUrl)
      return previous.filter((item) => item.id !== id)
    })
  }

  const removePendingLink = (id: string) => {
    setPendingLinks((previous) => previous.filter((item) => item.id !== id))
  }

  const handleAddLink = () => {
    const url = linkInput.trim()

    if (!isSafeHttpUrl(url)) {
      setLinkInputError('Enter a valid http:// or https:// link.')
      return
    }

    if (pendingLinks.length >= 5) {
      setLinkInputError('You can share up to 5 links per message.')
      return
    }

    if (!pendingLinks.some((item) => item.url === url)) {
      setPendingLinks((previous) => [...previous, { id: `link-${Date.now()}`, url }])
    }

    setLinkInput('')
    setLinkInputError('')
    setShowLinkInput(false)
  }

  const clearPendingAttachments = () => {
    pendingFiles.forEach((item) => {
      if (item.previewUrl) URL.revokeObjectURL(item.previewUrl)
    })
    setPendingFiles([])
    setPendingLinks([])
  }

  const handleDownloadAttachment = async (attachment: EmployeeAiAttachment) => {
    try {
      await employeeAiAssistantService.downloadAttachment(attachment)
    } catch (e) {
      setNotice({ type: 'error', message: getApiErrorMessage(e, 'Failed to download the attachment.') })
    }
  }

  const typedLinkPreview = useMemo(() => {
    const match = input.match(/https?:\/\/[^\s<]+/i)
    return match && isSafeHttpUrl(match[0]) ? match[0] : null
  }, [input])

  const handleSend = async () => {
    const text = input.trim()
    const files = pendingFiles.map((item) => item.file)
    const links = pendingLinks.map((item) => item.url)

    if ((!text && files.length === 0 && links.length === 0) || sending) return

    if (usage && usage.remaining <= 0) {
      setNotice({ type: 'error', message: 'You have reached your daily AI usage limit. Please try again tomorrow.' })
      return
    }

    setSending(true)
    setNotice(null)
    setInput('')
    setPendingFiles((previous) => previous.map((item) => ({ ...item, status: 'uploading', error: undefined })))

    const optimisticAttachments: EmployeeAiAttachment[] = pendingFiles.map((item, index) => ({
      id: `temp-attachment-${index}`,
      original_filename: item.file.name,
      mime_type: item.file.type || null,
      file_size: item.file.size,
      extension: null,
      processing_status: 'processing',
    }))

    const optimistic: EmployeeAiMessage = {
      id: `temp-${Date.now()}`,
      conversation_id: selectedConversationId,
      role: 'user',
      content: text,
      attachments: optimisticAttachments,
      created_at: new Date().toISOString(),
    }
    setMessages((prev) => [...prev, optimistic])

    try {
      const result = await employeeAiAssistantService.chat(
        selectedConversationId,
        text,
        languagePreference,
        files,
        links,
      )
      if (result.conversation_id && !selectedConversationId) {
        setSelectedConversationId(Number(result.conversation_id))
      }

      // Replace the optimistic bubble with the persisted user message so the
      // message and its attachments survive a refresh, then append the reply.
      setMessages((prev) => {
        const next = prev.filter((m) => String(m.id) !== String(optimistic.id))
        const persistedUser = result.user_message ?? null
        if (persistedUser) {
          if (!next.some((m) => String(m.id) === String(persistedUser.id))) next.push(persistedUser)
        } else {
          next.push(optimistic)
        }
        if (result.message && !next.some((m) => String(m.id) === String(result.message.id))) {
          next.push(result.message)
        }
        return next
      })

      // Refresh the Conversation History entry in place.
      if (result.conversation) {
        setConversations((prev) => {
          const next = prev.filter((c) => String(c.id) !== String(result.conversation_id))
          return [result.conversation as EmployeeAiConversation, ...next]
        })
      } else {
        void loadConversations(search)
      }

      clearPendingAttachments()

      if (!result.ok) {
        setNotice({ type: 'error', message: `${JPC_AIDE_NAME} is unavailable right now. Your message was saved; you can try again.` })
      }
    } catch (e) {
      setMessages((prev) => prev.filter((m) => String(m.id) !== String(optimistic.id)))
      setInput(text)
      setPendingFiles((previous) => previous.map((item) => ({
        ...item,
        status: 'error',
        error: 'Upload failed. Remove this file or try again.',
      })))
      setNotice({ type: 'error', message: getApiErrorMessage(e, 'Failed to send your message. Your text and attachments were kept so you can retry.') })
    } finally {
      setSending(false)
      void loadUsage()
    }
  }

  const handleRename = async () => {
    if (!renameTarget || !renameValue.trim()) return
    try {
      const updated = await employeeAiAssistantService.renameConversation(renameTarget.id, renameValue.trim())
      setConversations((prev) => prev.map((c) => (String(c.id) === String(updated.id) ? { ...c, ...updated } : c)))
      setRenameTarget(null)
      setRenameValue('')
      setNotice({ type: 'success', message: 'Conversation renamed.' })
    } catch (e) {
      setNotice({ type: 'error', message: getApiErrorMessage(e, 'Failed to rename conversation.') })
    }
  }

  const handleDeleteConversation = async () => {
    if (!deleteTarget) return
    try {
      await employeeAiAssistantService.deleteConversation(deleteTarget.id)
      setConversations((prev) => prev.filter((c) => String(c.id) !== String(deleteTarget.id)))
      if (String(selectedConversationId) === String(deleteTarget.id)) {
        setSelectedConversationId(null)
        setMessages([])
      }
      setDeleteTarget(null)
      setNotice({ type: 'success', message: 'Conversation deleted.' })
    } catch (e) {
      setNotice({ type: 'error', message: getApiErrorMessage(e, 'Failed to delete conversation.') })
    }
  }

  const handleOpenSaveSummary = (message: EmployeeAiMessage) => {
    setSaveTarget(message)
    setSaveTitle(selectedConversation?.title ? `${selectedConversation.title} Summary` : 'Accomplishment Summary')
    setSaveType(isSummaryLike(message.content) ? (message.content.toLowerCase().includes('weekly') ? 'weekly' : message.content.toLowerCase().includes('monthly') ? 'monthly' : message.content.toLowerCase().includes('daily') ? 'daily' : 'accomplishment') : 'accomplishment')
  }

  const handleSaveSummary = async () => {
    if (!selectedConversationId) { setNotice({ type: 'error', message: 'Start or open a conversation before saving a summary.' }); return }
    setSavingSummary(true)
    try {
      const saved = await employeeAiAssistantService.saveSummary({
        conversation_id: selectedConversationId,
        assistant_message_id: saveTarget?.id ?? null,
        summary_content: saveTarget?.content ?? undefined,
        title: saveTitle.trim() || undefined,
        summary_type: saveType,
      })
      setSavedSummaries((prev) => [saved, ...prev.filter((s) => s.id !== saved.id)])
      setSaveTarget(null)
      setNotice({ type: 'success', message: 'Summary saved. You can now use it in a report.' })
    } catch (e) {
      setNotice({ type: 'error', message: getApiErrorMessage(e, 'Failed to save summary.') })
    } finally {
      setSavingSummary(false)
    }
  }

  const handleCopy = async (text: string) => {
    try {
      await navigator.clipboard.writeText(text)
      setNotice({ type: 'success', message: 'Summary copied to clipboard.' })
    } catch {
      setNotice({ type: 'error', message: 'Unable to copy. You can manually select and copy the summary text.' })
    }
  }

  const handleUseSummaryInReport = (summary: EmployeeAiSavedSummary) => {
    setSummaryTransfer({
      summaryId: summary.id,
      title: summary.title,
      summaryType: summary.summary_type,
      content: summary.summary_content,
      conversationId: summary.conversation_id,
    })
    navigate(PATHS.employeeReportCreate)
  }

  const handleClearCurrent = () => {
    setSelectedConversationId(null)
    setMessages([])
    setInput('')
    clearPendingAttachments()
    setNotice({ type: 'info', message: 'Started a fresh view. Your previous conversations are still saved in history.' })
  }

  const latestAssistant = [...messages].reverse().find((m) => m.role === 'assistant')
  const latestIsSummary = latestAssistant ? isSummaryLike(latestAssistant.content) : false
  const composerDisabled = sending || Boolean(usage && usage.remaining <= 0)
  const attachmentCount = pendingFiles.length + pendingLinks.length
  const canSend = Boolean(input.trim() || pendingFiles.length > 0 || pendingLinks.length > 0)

  const handleLanguagePreferenceChange = async (next: AiLanguagePreference) => {
    const previous = languagePreference
    setLanguagePreference(next)
    setSavingLanguage(true)
    try {
      await updateAiLanguagePreference(next)
    } catch (e) {
      setLanguagePreference(previous)
      setNotice({ type: 'error', message: getApiErrorMessage(e, 'Failed to save language preference.') })
    } finally {
      setSavingLanguage(false)
    }
  }

  return (
    <div className="space-y-4 p-4 sm:p-6">
      <div className="flex flex-wrap items-center justify-between gap-3">
        <div className="flex items-start gap-3">
          <div className="mt-0.5 rounded-2xl bg-gradient-to-br from-blue-50 to-purple-50 p-2 ring-1 ring-indigo-100">
            <JpcAideLogo size={34} />
          </div>
          <div>
            <h1 className="text-2xl font-bold text-slate-900">{JPC_AIDE_NAME}</h1>
            <p className="text-sm font-medium text-indigo-700">{JPC_AIDE_TAGLINE}</p>
            <p className="mt-0.5 text-sm text-slate-500">Chat with {JPC_AIDE_NAME} to draft accomplishment summaries and improve report writing. Responses are based on information you provide.</p>
            {usage && (
              <div className="mt-1.5 flex items-center gap-2">
                <span className={`inline-flex items-center rounded-md px-2.5 py-0.5 text-xs font-semibold ${usage.remaining > 0 ? 'bg-indigo-50 text-indigo-700 ring-1 ring-inset ring-indigo-700/10' : 'bg-amber-50 text-amber-800 ring-1 ring-inset ring-amber-700/10'}`}>
                  Daily AI Requests: {usage.remaining} / {usage.limit} remaining
                </span>
              </div>
            )}
          </div>
        </div>
        <div className="flex flex-wrap items-end gap-2">
          <label className="flex flex-col gap-1 text-xs font-medium text-slate-600">
            <span>Language Preference</span>
            <select
              value={languagePreference}
              onChange={(e) => void handleLanguagePreferenceChange(e.target.value as AiLanguagePreference)}
              disabled={savingLanguage}
              className="rounded-lg border border-slate-200 bg-white px-3 py-2 text-sm font-medium text-slate-700 focus:border-indigo-400 focus:outline-none focus:ring-2 focus:ring-indigo-100 disabled:opacity-60"
              aria-label="AI language preference"
            >
              {AI_LANGUAGE_OPTIONS.map((option) => (
                <option key={option.value} value={option.value}>{option.label}</option>
              ))}
            </select>
          </label>
          <button type="button" onClick={() => setShowHistory((v) => !v)} className="rounded-lg border border-slate-200 bg-white px-3 py-2 text-sm font-medium text-slate-700 hover:bg-slate-50 lg:hidden">{showHistory ? 'Hide History' : 'Show History'}</button>
          <button type="button" onClick={handleNewChat} className="rounded-lg bg-blue-600 px-4 py-2 text-sm font-medium text-white hover:bg-blue-700">New Chat</button>
          <button type="button" onClick={handleClearCurrent} className="rounded-lg border border-slate-200 bg-white px-4 py-2 text-sm font-medium text-slate-700 hover:bg-slate-50">Clear Conversation</button>
        </div>
      </div>

      {notice && (
        <div className={`rounded-lg border px-4 py-3 text-sm ${notice.type === 'error' ? 'border-red-200 bg-red-50 text-red-700' : notice.type === 'success' ? 'border-green-200 bg-green-50 text-green-700' : 'border-blue-200 bg-blue-50 text-blue-700'}`}>
          <div className="flex items-start justify-between gap-3">
            <span>{notice.message}</span>
            <button type="button" onClick={() => setNotice(null)} className="text-current opacity-70 hover:opacity-100">×</button>
          </div>
        </div>
      )}

      <div className="grid gap-4 lg:grid-cols-[320px_minmax(0,1fr)]">
        <aside className={`${showHistory ? 'block' : 'hidden'} space-y-4 lg:block`}>
          <div className="rounded-xl border border-slate-200 bg-white p-4 shadow-sm">
            <div className="mb-3 flex items-center justify-between">
              <h2 className="text-sm font-semibold text-slate-900">Conversation History</h2>
              {loadingConversations && <span className="text-xs text-slate-400">Loading…</span>}
            </div>
            <form onSubmit={handleSearch} className="mb-3 flex gap-2">
              <input value={search} onChange={(e) => setSearch(e.target.value)} placeholder="Search conversations" className="w-full rounded-lg border border-slate-300 px-3 py-2 text-sm focus:border-blue-500 focus:outline-none focus:ring-2 focus:ring-blue-100" />
              <button type="submit" className="rounded-lg border border-slate-200 px-3 py-2 text-sm text-slate-700 hover:bg-slate-50">Search</button>
            </form>
            <div className="max-h-[420px] space-y-2 overflow-y-auto pr-1">
              {conversations.length === 0 ? (
                <p className="rounded-lg bg-slate-50 p-3 text-sm text-slate-500">No conversations yet. Start a new chat to begin.</p>
              ) : conversations.map((conv) => {
                const active = String(conv.id) === String(selectedConversationId)
                return (
                  <div key={String(conv.id)} className={`rounded-lg border p-3 ${active ? 'border-blue-300 bg-blue-50' : 'border-slate-200 bg-white hover:border-slate-300'}`}>
                    <button type="button" onClick={() => setSelectedConversationId(Number(conv.id))} className="w-full text-left">
                      <div className="truncate text-sm font-medium text-slate-900">{conv.title || 'Untitled conversation'}</div>
                      <div className="mt-1 text-xs text-slate-500">{shortDate(conv.last_message_at || conv.updated_at || conv.created_at)} · {conv.message_count ?? 0} messages</div>
                    </button>
                    <div className="mt-2 flex gap-2">
                      <button type="button" onClick={() => { setRenameTarget(conv); setRenameValue(conv.title || '') }} className="text-xs font-medium text-blue-700 hover:underline">Rename</button>
                      <button type="button" onClick={() => setDeleteTarget(conv)} className="text-xs font-medium text-red-600 hover:underline">Delete</button>
                    </div>
                  </div>
                )
              })}
            </div>
          </div>

          <div className="rounded-xl border border-slate-200 bg-white p-4 shadow-sm">
            <div className="mb-3 flex items-center justify-between">
              <h2 className="text-sm font-semibold text-slate-900">Saved Summaries</h2>
              {loadingSummaries && <span className="text-xs text-slate-400">Loading…</span>}
            </div>
            <div className="max-h-[320px] space-y-3 overflow-y-auto pr-1">
              {savedSummaries.length === 0 ? (
                <p className="rounded-lg bg-slate-50 p-3 text-sm text-slate-500">No saved summaries yet. Generate a summary in chat and click Save Summary.</p>
              ) : savedSummaries.map((summary) => (
                <SummaryCard
                  key={summary.id}
                  summary={summary}
                  onCopy={handleCopy}
                  onUseInReport={handleUseSummaryInReport}
                  onDelete={async (s) => {
                    if (!window.confirm('Delete this saved summary?')) return
                    try {
                      await employeeAiAssistantService.deleteSummary(s.id)
                      setSavedSummaries((prev) => prev.filter((x) => x.id !== s.id))
                      setNotice({ type: 'success', message: 'Saved summary deleted.' })
                    } catch (e) {
                      setNotice({ type: 'error', message: getApiErrorMessage(e, 'Failed to delete saved summary.') })
                    }
                  }}
                />
              ))}
            </div>
          </div>
        </aside>

        <section className="flex min-h-[70vh] flex-col rounded-xl border border-slate-200 bg-white shadow-sm">
          <div className="border-b border-slate-200 px-4 py-3 sm:px-5">
            <div className="flex flex-wrap items-center justify-between gap-3">
              <div className="flex items-center gap-2">
                <JpcAideLogo size={22} />
                <div>
                  <h2 className="text-base font-semibold text-slate-900">{selectedConversation?.title || 'New conversation'}</h2>
                  <p className="text-xs text-slate-500">Messages are saved to your account. {JPC_AIDE_NAME} uses only the details you provide.</p>
                </div>
              </div>
              {latestAssistant && (
                <div className="flex flex-wrap gap-2">
                  {latestIsSummary && <button type="button" onClick={() => handleOpenSaveSummary(latestAssistant)} className="rounded-lg border border-blue-200 bg-blue-50 px-3 py-2 text-sm font-medium text-blue-700 hover:bg-blue-100">Save Summary</button>}
                  <button type="button" onClick={() => handleOpenSaveSummary(latestAssistant)} className="rounded-lg border border-slate-200 px-3 py-2 text-sm font-medium text-slate-700 hover:bg-slate-50">Save Latest Response</button>
                </div>
              )}
            </div>
          </div>

          <div className="flex-1 space-y-4 overflow-y-auto bg-slate-50/60 px-4 py-4 sm:px-5">
            {loadingMessages ? (
              <div className="rounded-lg bg-white p-4 text-sm text-slate-500 shadow-sm">Loading messages…</div>
            ) : messages.length === 0 ? (
              <div className="rounded-xl border border-indigo-100 bg-gradient-to-br from-white to-indigo-50/30 p-5 shadow-sm">
                <div className="flex items-start gap-3">
                  <JpcAideLogo size={40} className="shrink-0" />
                  <div className="min-w-0">
                    <p className="text-sm font-semibold text-slate-900">Hello, {employeeName}! I&apos;m {JPC_AIDE_NAME}, your intelligent productivity assistant.</p>
                    <p className="mt-3 text-sm text-slate-700">I can help you with accomplishment summaries, report writing, organizing completed tasks, challenges, and next plans using only the information you provide.</p>
                    <p className="mt-3 text-sm text-slate-600">You can message me in English, Filipino/Tagalog, or Taglish. Your conversation history and saved summaries will be preserved.</p>
                    <p className="mt-3 text-sm font-medium text-slate-900">Type your message below to get started.</p>
                  </div>
                </div>
              </div>
            ) : null}

            {messages.filter((m) => m.role === 'user' || m.role === 'assistant').map((message) => {
              const isUser = message.role === 'user'
              const showSave = message.role === 'assistant'
              return (
                <div key={String(message.id)} className={`flex ${isUser ? 'justify-end' : 'justify-start'}`}>
                  <div className={`min-w-0 max-w-[92%] rounded-2xl px-4 py-3 shadow-sm sm:max-w-[80%] ${isUser ? 'rounded-br-md bg-blue-600 text-white' : 'rounded-bl-md border border-slate-200 bg-white text-slate-800'}`}>
                    {!isUser && (
                      <div className="mb-2 flex items-center gap-2 text-[11px] font-semibold uppercase tracking-wide text-indigo-700">
                        <JpcAideLogo size={14} />
                        <span>{JPC_AIDE_NAME}</span>
                        <span className="rounded-full bg-indigo-50 px-1.5 py-0.5 text-[10px] font-bold normal-case text-indigo-600">AI-generated</span>
                      </div>
                    )}
                    {isUser && <div className="mb-1 text-[11px] font-semibold uppercase tracking-wide text-blue-100">You</div>}
                    {isUser ? (
                      message.content ? (
                        <div className="whitespace-pre-wrap break-words text-sm leading-6">{linkifyText(message.content)}</div>
                      ) : null
                    ) : (
                      <AiMarkdown content={message.content} />
                    )}
                    {message.attachments && message.attachments.length > 0 ? (
                      <MessageAttachmentList
                        attachments={message.attachments}
                        isUser={isUser}
                        onDownload={(attachment) => void handleDownloadAttachment(attachment)}
                      />
                    ) : null}
                    <div className={`mt-2 flex flex-wrap items-center gap-3 text-[11px] ${isUser ? 'text-blue-100' : 'text-slate-400'}`}>
                      <span>{formatDate(message.created_at)}</span>
                      {showSave && !String(message.id).startsWith('temp-') ? (
                        <button type="button" onClick={() => handleOpenSaveSummary(message)} className={`font-medium ${isUser ? 'text-white underline' : 'text-blue-700 hover:underline'}`}>Save Summary</button>
                      ) : null}
                    </div>
                  </div>
                </div>
              )
            })}

            {sending && <TypingIndicator />}
            <div ref={messagesEndRef} />
          </div>

          {usage && usage.remaining <= 0 && (
            <div className="border-t border-amber-200 bg-amber-50 p-3 text-xs font-medium text-amber-800">
              You have reached your daily AI usage limit. Please try again tomorrow.
            </div>
          )}

          <div
            className={`relative border-t border-slate-200 bg-white p-4 transition-colors sm:p-5 ${dragActive ? 'bg-blue-50' : ''}`}
            onDragOver={(e) => { e.preventDefault(); if (!composerDisabled) setDragActive(true) }}
            onDragLeave={(e) => { if (!e.currentTarget.contains(e.relatedTarget as Node)) setDragActive(false) }}
            onDrop={(e) => {
              e.preventDefault()
              setDragActive(false)
              if (!composerDisabled) addPendingFiles(e.dataTransfer.files)
            }}
          >
            {dragActive && (
              <div className="pointer-events-none absolute inset-2 z-10 flex items-center justify-center rounded-xl border-2 border-dashed border-blue-400 bg-blue-50/95 text-sm font-medium text-blue-700">
                Drop files here to attach
              </div>
            )}

            <label htmlFor="employee-ai-message" className="mb-2 block text-sm font-medium text-slate-700">Message</label>

            <AiChatAttachmentTray
              files={pendingFiles}
              links={pendingLinks}
              disabled={sending}
              onRemoveFile={removePendingFile}
              onRemoveLink={removePendingLink}
            />

            {typedLinkPreview && attachmentCount === 0 && (
              <div className="mb-3 flex items-center gap-2 rounded-lg border border-blue-200 bg-blue-50 px-3 py-2 text-xs text-blue-800">
                <span aria-hidden="true">🔗</span>
                <span className="font-medium">Link preview:</span>
                <a href={typedLinkPreview} target="_blank" rel="noopener noreferrer nofollow" className="truncate underline">{typedLinkPreview}</a>
              </div>
            )}

            <div className="flex items-start gap-2">
              <div className="relative pt-0.5">
                <button
                  type="button"
                  aria-label="Add attachment"
                  aria-expanded={attachmentMenuOpen}
                  aria-haspopup="menu"
                  onClick={() => setAttachmentMenuOpen((open) => !open)}
                  disabled={composerDisabled}
                  className="rounded-xl border border-slate-300 bg-white px-3 py-2.5 text-lg leading-none text-slate-600 hover:bg-slate-50 disabled:cursor-not-allowed disabled:opacity-50"
                >
                  📎
                </button>

                {attachmentMenuOpen && (
                  <div role="menu" aria-label="Attachment options" className="absolute bottom-full left-0 z-20 mb-2 w-56 overflow-hidden rounded-xl border border-slate-200 bg-white py-1 shadow-xl">
                    <button type="button" role="menuitem" onClick={() => { documentInputRef.current?.click(); setAttachmentMenuOpen(false) }} className="flex w-full items-center gap-2 px-3 py-2 text-left text-sm text-slate-700 hover:bg-slate-50">
                      <span aria-hidden="true">📄</span> Upload Documents
                    </button>
                    <button type="button" role="menuitem" onClick={() => { imageInputRef.current?.click(); setAttachmentMenuOpen(false) }} className="flex w-full items-center gap-2 px-3 py-2 text-left text-sm text-slate-700 hover:bg-slate-50">
                      <span aria-hidden="true">🖼️</span> Upload Images
                    </button>
                    <button type="button" role="menuitem" onClick={() => { spreadsheetInputRef.current?.click(); setAttachmentMenuOpen(false) }} className="flex w-full items-center gap-2 px-3 py-2 text-left text-sm text-slate-700 hover:bg-slate-50">
                      <span aria-hidden="true">📊</span> Upload Spreadsheets
                    </button>
                    <button type="button" role="menuitem" onClick={() => { setShowLinkInput(true); setAttachmentMenuOpen(false); setLinkInputError('') }} className="flex w-full items-center gap-2 px-3 py-2 text-left text-sm text-slate-700 hover:bg-slate-50">
                      <span aria-hidden="true">🔗</span> Share a Link
                    </button>
                  </div>
                )}

                <input
                  ref={documentInputRef}
                  type="file"
                  multiple
                  accept={AI_DOCUMENT_ACCEPT}
                  className="hidden"
                  onChange={(e) => { addPendingFiles(e.target.files); e.target.value = '' }}
                />
                <input
                  ref={imageInputRef}
                  type="file"
                  multiple
                  accept={AI_IMAGE_ACCEPT}
                  className="hidden"
                  onChange={(e) => { addPendingFiles(e.target.files); e.target.value = '' }}
                />
                <input
                  ref={spreadsheetInputRef}
                  type="file"
                  multiple
                  accept={AI_SPREADSHEET_ACCEPT}
                  className="hidden"
                  onChange={(e) => { addPendingFiles(e.target.files); e.target.value = '' }}
                />
              </div>

              <textarea
                id="employee-ai-message"
                rows={4}
                value={input}
                onChange={(e) => setInput(e.target.value.slice(0, 4000))}
                onKeyDown={(e) => { if (e.key === 'Enter' && !e.shiftKey) { e.preventDefault(); void handleSend() } }}
                placeholder={usage && usage.remaining <= 0 ? 'You have reached your daily AI usage limit. Please try again tomorrow.' : 'Describe your completed tasks, accomplishments, challenges, attach a document, or ask for help drafting a summary...'}
                className="min-h-[104px] flex-1 resize-y rounded-xl border border-slate-300 px-4 py-3 text-sm focus:border-blue-500 focus:outline-none focus:ring-2 focus:ring-blue-100 disabled:bg-slate-50 disabled:cursor-not-allowed"
                disabled={composerDisabled}
              />

              <button
                type="button"
                onClick={() => void handleSend()}
                disabled={composerDisabled || !canSend}
                className="rounded-lg bg-blue-600 px-5 py-2.5 text-sm font-medium text-white hover:bg-blue-700 disabled:cursor-not-allowed disabled:opacity-50"
              >
                {sending ? 'Sending...' : 'Send'}
              </button>
            </div>

            {showLinkInput && (
              <form
                onSubmit={(e) => { e.preventDefault(); handleAddLink() }}
                className="mt-3 rounded-xl border border-blue-200 bg-blue-50 p-3"
              >
                <label htmlFor="employee-ai-link" className="mb-1 block text-xs font-semibold uppercase tracking-wide text-blue-800">Share a link</label>
                <div className="flex flex-wrap gap-2">
                  <input
                    id="employee-ai-link"
                    type="url"
                    value={linkInput}
                    onChange={(e) => { setLinkInput(e.target.value); setLinkInputError('') }}
                    placeholder="https://example.com/document"
                    className="min-w-0 flex-1 rounded-lg border border-blue-200 bg-white px-3 py-2 text-sm focus:border-blue-500 focus:outline-none focus:ring-2 focus:ring-blue-200"
                    maxLength={2048}
                  />
                  <button type="submit" className="rounded-lg bg-blue-600 px-4 py-2 text-sm font-medium text-white hover:bg-blue-700">Add link</button>
                  <button type="button" onClick={() => { setShowLinkInput(false); setLinkInput(''); setLinkInputError('') }} className="rounded-lg border border-blue-200 bg-white px-4 py-2 text-sm text-slate-700">Cancel</button>
                </div>
                {linkInputError ? <p className="mt-1 text-xs font-medium text-red-700">{linkInputError}</p> : <p className="mt-1 text-xs text-blue-700">Only http:// and https:// links are accepted. JPC AIDE never fetches external links automatically.</p>}
              </form>
            )}

            <div className="mt-3 flex flex-wrap items-center justify-between gap-3">
              <span className="text-xs text-slate-400">
                {input.length}/4000 · {attachmentCount}/5 attachments · Enter to send, Shift+Enter for a new line
              </span>
              <span className="text-xs text-slate-400">PDF, Word, Excel, PowerPoint, TXT, CSV, JPG, PNG, WEBP · max 20 MB each</span>
            </div>
          </div>
        </section>
      </div>

      {renameTarget && (
        <div className="fixed inset-0 z-50 flex items-center justify-center bg-black/40 p-4">
          <div className="w-full max-w-md rounded-xl bg-white p-5 shadow-xl">
            <h3 className="text-lg font-semibold text-slate-900">Rename conversation</h3>
            <input value={renameValue} onChange={(e) => setRenameValue(e.target.value)} className="mt-4 w-full rounded-lg border border-slate-300 px-3 py-2 text-sm focus:border-blue-500 focus:outline-none focus:ring-2 focus:ring-blue-100" maxLength={120} />
            <div className="mt-5 flex justify-end gap-2">
              <button type="button" onClick={() => setRenameTarget(null)} className="rounded-lg border border-slate-200 px-4 py-2 text-sm text-slate-700">Cancel</button>
              <button type="button" onClick={() => void handleRename()} className="rounded-lg bg-blue-600 px-4 py-2 text-sm font-medium text-white">Save</button>
            </div>
          </div>
        </div>
      )}

      {deleteTarget && (
        <div className="fixed inset-0 z-50 flex items-center justify-center bg-black/40 p-4">
          <div className="w-full max-w-md rounded-xl bg-white p-5 shadow-xl">
            <h3 className="text-lg font-semibold text-slate-900">Delete conversation?</h3>
            <p className="mt-2 text-sm text-slate-600">“{deleteTarget.title || 'Untitled conversation'}” will be removed from your history. This action cannot be undone from the interface.</p>
            <div className="mt-5 flex justify-end gap-2">
              <button type="button" onClick={() => setDeleteTarget(null)} className="rounded-lg border border-slate-200 px-4 py-2 text-sm text-slate-700">Cancel</button>
              <button type="button" onClick={() => void handleDeleteConversation()} className="rounded-lg bg-red-600 px-4 py-2 text-sm font-medium text-white">Delete</button>
            </div>
          </div>
        </div>
      )}

      {saveTarget && selectedConversationId && (
        <div className="fixed inset-0 z-50 flex items-center justify-center bg-black/40 p-4">
          <div className="w-full max-w-2xl rounded-xl bg-white p-5 shadow-xl">
            <div className="flex items-center gap-2">
              <JpcAideLogo size={22} />
              <h3 className="text-lg font-semibold text-slate-900">Save Summary</h3>
            </div>
            <p className="mt-1 text-sm text-slate-600">Save this {JPC_AIDE_NAME} response so you can reuse it in the Create Report form.</p>
            <div className="mt-4 grid gap-4 sm:grid-cols-2">
              <div>
                <label className="mb-1 block text-sm font-medium text-slate-700">Title</label>
                <input value={saveTitle} onChange={(e) => setSaveTitle(e.target.value)} className="w-full rounded-lg border border-slate-300 px-3 py-2 text-sm" maxLength={120} />
              </div>
              <div>
                <label className="mb-1 block text-sm font-medium text-slate-700">Summary type</label>
                <select value={saveType} onChange={(e) => setSaveType(e.target.value)} className="w-full rounded-lg border border-slate-300 px-3 py-2 text-sm">
                  <option value="daily">Daily accomplishment</option>
                  <option value="weekly">Weekly accomplishment</option>
                  <option value="monthly">Monthly accomplishment</option>
                  <option value="accomplishment">Accomplishment summary</option>
                  <option value="report_draft">Report draft</option>
                </select>
              </div>
            </div>
            <div className="mt-4">
              <label className="mb-1 block text-sm font-medium text-slate-700">Summary preview</label>
              <div className="max-h-56 overflow-auto rounded-lg border border-slate-200 bg-slate-50 p-3">
                <AiMarkdown content={saveTarget.content} />
              </div>
            </div>
            <div className="mt-5 flex flex-wrap justify-end gap-2">
              <button type="button" onClick={() => setSaveTarget(null)} className="rounded-lg border border-slate-200 px-4 py-2 text-sm text-slate-700">Cancel</button>
              <button type="button" onClick={() => void handleSaveSummary()} disabled={savingSummary} className="rounded-lg bg-blue-600 px-4 py-2 text-sm font-medium text-white disabled:opacity-50">{savingSummary ? 'Saving...' : 'Save Summary'}</button>
            </div>
          </div>
        </div>
      )}
    </div>
  )
}
