import { describe, expect, it } from 'vitest'
import {
  AI_ATTACHMENT_MAX_BYTES,
  attachmentStatusLabel,
  describeAttachmentType,
  formatFileSize,
  isSafeHttpUrl,
  linkHostname,
  validateChatAttachment,
} from './aiAttachments'

describe('JPC AIDE attachment helpers', () => {
  it('formats sizes and describes supported types', () => {
    expect(formatFileSize(512)).toBe('1 KB')
    expect(formatFileSize(2 * 1024 * 1024)).toBe('2.0 MB')
    expect(describeAttachmentType('Report.PDF')).toBe('PDF document')
    expect(describeAttachmentType('budget.xlsx')).toBe('Spreadsheet')
    expect(describeAttachmentType('photo.webp')).toBe('Image')
  })

  it('accepts allowed files within the limit', () => {
    expect(validateChatAttachment({ name: 'report.pdf', size: 1024 }, 0)).toBeNull()
    expect(validateChatAttachment({ name: 'photo.JPG', size: 1024 }, 4)).toBeNull()
  })

  it('rejects dangerous extensions, empty files, oversized files and too many files', () => {
    expect(validateChatAttachment({ name: 'malware.exe', size: 100 }, 0)).toContain('not an allowed file type')
    expect(validateChatAttachment({ name: 'script.php', size: 100 }, 0)).toContain('not an allowed file type')
    expect(validateChatAttachment({ name: 'empty.txt', size: 0 }, 0)).toContain('empty')
    expect(validateChatAttachment({ name: 'large.pdf', size: AI_ATTACHMENT_MAX_BYTES + 1 }, 0)).toContain('larger than 20 MB')
    expect(validateChatAttachment({ name: 'sixth.pdf', size: 10 }, 5)).toContain('up to 5 files')
  })

  it('only treats http(s) URLs as safe', () => {
    expect(isSafeHttpUrl('https://jpc.edu.ph/report')).toBe(true)
    expect(isSafeHttpUrl('http://localhost:8000/file')).toBe(true)
    expect(isSafeHttpUrl('javascript:alert(1)')).toBe(false)
    expect(isSafeHttpUrl('data:text/html,hello')).toBe(false)
    expect(isSafeHttpUrl('not a url')).toBe(false)
    expect(linkHostname('https://jpc.edu.ph/report')).toBe('jpc.edu.ph')
  })

  it('labels processing states honestly', () => {
    expect(attachmentStatusLabel('completed')).toBe('Text extracted')
    expect(attachmentStatusLabel('unsupported')).toBe('Cannot process')
    expect(attachmentStatusLabel('failed')).toBe('Upload failed')
    expect(attachmentStatusLabel('processing')).toBe('Processing…')
  })
})
