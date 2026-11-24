import { render, screen } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { describe, expect, it, vi } from 'vitest'
import { AiChatAttachmentTray, type PendingChatAttachment, type PendingChatLink } from './AiChatAttachmentTray'

function pendingFile(overrides: Partial<PendingChatAttachment> = {}): PendingChatAttachment {
  return {
    id: 'file-1',
    file: new File(['hello'], 'accomplishment.pdf', { type: 'application/pdf' }),
    status: 'ready',
    ...overrides,
  }
}

describe('AiChatAttachmentTray', () => {
  it('previews file name, type, size and status before sending', () => {
    render(
      <AiChatAttachmentTray
        files={[pendingFile()]}
        links={[]}
        onRemoveFile={vi.fn()}
        onRemoveLink={vi.fn()}
      />,
    )

    expect(screen.getByText('accomplishment.pdf')).toBeInTheDocument()
    expect(screen.getByText(/PDF document/)).toBeInTheDocument()
    expect(screen.getByText('Ready to send')).toBeInTheDocument()
  })

  it('shows an image thumbnail when a local preview exists', () => {
    render(
      <AiChatAttachmentTray
        files={[pendingFile({ previewUrl: 'blob:preview', file: new File(['x'], 'photo.png', { type: 'image/png' }) })]}
        links={[]}
        onRemoveFile={vi.fn()}
        onRemoveLink={vi.fn()}
      />,
    )

    expect(screen.getByAltText('Preview of photo.png')).toHaveAttribute('src', 'blob:preview')
  })

  it('removes files and links before sending', async () => {
    const user = userEvent.setup()
    const onRemoveFile = vi.fn()
    const onRemoveLink = vi.fn()
    const link: PendingChatLink = { id: 'link-1', url: 'https://jpc.edu.ph/guidelines' }

    render(
      <AiChatAttachmentTray
        files={[pendingFile()]}
        links={[link]}
        onRemoveFile={onRemoveFile}
        onRemoveLink={onRemoveLink}
      />,
    )

    await user.click(screen.getByRole('button', { name: 'Remove accomplishment.pdf' }))
    expect(onRemoveFile).toHaveBeenCalledWith('file-1')

    expect(screen.getByText('jpc.edu.ph')).toBeInTheDocument()
    await user.click(screen.getByRole('button', { name: `Remove link ${link.url}` }))
    expect(onRemoveLink).toHaveBeenCalledWith('link-1')
  })
})
