/**
 * Client-side helpers for the JPC AIDE attachment composer.
 *
 * These checks improve the user experience only. The Laravel endpoint repeats
 * extension, MIME and size validation server-side and remains authoritative.
 */

export const AI_ATTACHMENT_MAX_FILES = 5
export const AI_ATTACHMENT_MAX_BYTES = 20 * 1024 * 1024

export const AI_ATTACHMENT_EXTENSIONS = [
  'pdf',
  'doc',
  'docx',
  'xls',
  'xlsx',
  'ppt',
  'pptx',
  'txt',
  'csv',
  'jpg',
  'jpeg',
  'png',
  'webp',
] as const

export const AI_DOCUMENT_ACCEPT =
  '.pdf,.doc,.docx,.ppt,.pptx,.txt,.csv,application/pdf,application/msword,application/vnd.openxmlformats-officedocument.wordprocessingml.document,application/vnd.ms-powerpoint,application/vnd.openxmlformats-officedocument.presentationml.presentation,text/plain,text/csv'

export const AI_IMAGE_ACCEPT = '.jpg,.jpeg,.png,.webp,image/jpeg,image/png,image/webp'

export const AI_SPREADSHEET_ACCEPT =
  '.xls,.xlsx,.csv,application/vnd.ms-excel,application/vnd.openxmlformats-officedocument.spreadsheetml.sheet,text/csv,text/plain'

export function attachmentExtension(filename: string): string {
  const parts = filename.toLowerCase().split('.')
  return parts.length > 1 ? parts.pop() ?? '' : ''
}

export function formatFileSize(bytes: number | null | undefined): string {
  if (!bytes || bytes <= 0) return '0 KB'
  if (bytes >= 1024 * 1024) {
    const mb = bytes / (1024 * 1024)
    return `${mb >= 10 ? Math.round(mb) : mb.toFixed(1)} MB`
  }
  return `${Math.max(1, Math.round(bytes / 1024))} KB`
}

export function describeAttachmentType(filename: string): string {
  const extension = attachmentExtension(filename)

  switch (extension) {
    case 'pdf':
      return 'PDF document'
    case 'doc':
    case 'docx':
      return 'Word document'
    case 'xls':
    case 'xlsx':
      return 'Spreadsheet'
    case 'csv':
      return 'CSV file'
    case 'ppt':
    case 'pptx':
      return 'Presentation'
    case 'txt':
      return 'Text file'
    case 'jpg':
    case 'jpeg':
    case 'png':
    case 'webp':
      return 'Image'
    default:
      return extension ? extension.toUpperCase() : 'File'
  }
}

export function isAllowedAttachmentExtension(filename: string): boolean {
  return (AI_ATTACHMENT_EXTENSIONS as readonly string[]).includes(attachmentExtension(filename))
}

/**
 * Returns a user-facing error, or null when the file may be queued locally.
 */
export function validateChatAttachment(
  file: { name: string; size: number },
  currentCount: number,
): string | null {
  if (currentCount >= AI_ATTACHMENT_MAX_FILES) {
    return `You can attach up to ${AI_ATTACHMENT_MAX_FILES} files per message.`
  }

  if (!isAllowedAttachmentExtension(file.name)) {
    return `${file.name} is not an allowed file type. Use PDF, Word, Excel, PowerPoint, text, CSV, JPG, PNG, or WEBP.`
  }

  if (!Number.isFinite(file.size) || file.size <= 0) {
    return `${file.name} is empty and cannot be uploaded.`
  }

  if (file.size > AI_ATTACHMENT_MAX_BYTES) {
    return `${file.name} is larger than 20 MB.`
  }

  return null
}

/** Only http(s) URLs are clickable; javascript/data URLs are never trusted. */
export function isSafeHttpUrl(value: string): boolean {
  const trimmed = value.trim()
  if (!trimmed) return false

  try {
    const parsed = new URL(trimmed)
    return (parsed.protocol === 'http:' || parsed.protocol === 'https:') && Boolean(parsed.hostname)
  } catch {
    return false
  }
}

export function linkHostname(value: string): string {
  try {
    return new URL(value).hostname
  } catch {
    return value
  }
}

export function attachmentStatusLabel(status: string | null | undefined): string {
  switch (status) {
    case 'ready':
      return 'Ready to send'
    case 'uploading':
      return 'Uploading…'
    case 'error':
    case 'failed':
      return 'Upload failed'
    case 'pending':
    case 'processing':
      return 'Processing…'
    case 'completed':
      return 'Text extracted'
    case 'unsupported':
      return 'Cannot process'
    default:
      return status ? status.replace(/_/g, ' ') : 'Unknown status'
  }
}

export function attachmentStatusClass(status: string | null | undefined): string {
  switch (status) {
    case 'completed':
      return 'text-emerald-700'
    case 'unsupported':
      return 'text-amber-700'
    case 'failed':
    case 'error':
      return 'text-red-700'
    case 'uploading':
    case 'processing':
    case 'pending':
      return 'text-blue-700'
    default:
      return 'text-slate-500'
  }
}
