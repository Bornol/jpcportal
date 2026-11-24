import {
  attachmentStatusClass,
  attachmentStatusLabel,
  describeAttachmentType,
  formatFileSize,
  linkHostname,
} from '../../utils/aiAttachments'

export type PendingAttachmentStatus = 'ready' | 'uploading' | 'error'

export interface PendingChatAttachment {
  id: string
  file: File
  previewUrl?: string
  status: PendingAttachmentStatus
  error?: string
}

export interface PendingChatLink {
  id: string
  url: string
}

interface Props {
  files: PendingChatAttachment[]
  links: PendingChatLink[]
  disabled?: boolean
  onRemoveFile: (id: string) => void
  onRemoveLink: (id: string) => void
}

/**
 * Preview tray for files and links queued in the JPC AIDE composer. Nothing is
 * uploaded until Send is pressed; removing an item revokes its local preview.
 */
export function AiChatAttachmentTray({ files, links, disabled, onRemoveFile, onRemoveLink }: Props) {
  if (files.length === 0 && links.length === 0) {
    return null
  }

  return (
    <div className="mb-3 space-y-2" aria-label="Attachments ready to send">
      {files.map((item) => {
        const isImage = Boolean(item.previewUrl)

        return (
          <div key={item.id} className="flex items-center gap-3 rounded-xl border border-slate-200 bg-slate-50 p-2.5">
            {isImage ? (
              <img
                src={item.previewUrl}
                alt={`Preview of ${item.file.name}`}
                className="h-12 w-12 shrink-0 rounded-lg object-cover ring-1 ring-slate-200"
              />
            ) : (
              <div className="flex h-12 w-12 shrink-0 items-center justify-center rounded-lg bg-white text-xs font-bold uppercase text-indigo-600 ring-1 ring-slate-200">
                {describeAttachmentType(item.file.name).slice(0, 4)}
              </div>
            )}

            <div className="min-w-0 flex-1">
              <p className="truncate text-sm font-medium text-slate-900" title={item.file.name}>{item.file.name}</p>
              <p className="mt-0.5 text-xs text-slate-500">
                {describeAttachmentType(item.file.name)} · {formatFileSize(item.file.size)}
              </p>
              <p className={`mt-0.5 text-xs font-medium ${attachmentStatusClass(item.status)}`}>
                {item.error || attachmentStatusLabel(item.status)}
              </p>
            </div>

            <button
              type="button"
              onClick={() => onRemoveFile(item.id)}
              disabled={disabled}
              aria-label={`Remove ${item.file.name}`}
              className="rounded-lg border border-slate-200 bg-white px-2.5 py-1.5 text-xs font-medium text-slate-600 hover:bg-slate-100 disabled:opacity-50"
            >
              Remove
            </button>
          </div>
        )
      })}

      {links.map((item) => (
        <div key={item.id} className="flex items-center gap-3 rounded-xl border border-blue-200 bg-blue-50 p-2.5">
          <div className="flex h-10 w-10 shrink-0 items-center justify-center rounded-lg bg-white text-blue-600 ring-1 ring-blue-200">
            ↗
          </div>
          <div className="min-w-0 flex-1">
            <p className="truncate text-sm font-medium text-slate-900">{linkHostname(item.url)}</p>
            <p className="truncate text-xs text-slate-500" title={item.url}>{item.url}</p>
            <p className="mt-0.5 text-xs font-medium text-blue-700">Link preview · external link (not fetched)</p>
          </div>
          <button
            type="button"
            onClick={() => onRemoveLink(item.id)}
            disabled={disabled}
            aria-label={`Remove link ${item.url}`}
            className="rounded-lg border border-blue-200 bg-white px-2.5 py-1.5 text-xs font-medium text-slate-600 hover:bg-blue-100 disabled:opacity-50"
          >
            Remove
          </button>
        </div>
      ))}
    </div>
  )
}
