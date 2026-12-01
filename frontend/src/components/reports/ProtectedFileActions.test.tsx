import { render, screen, waitFor } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import ProtectedFileActions from './ProtectedFileActions'
import { ApiError } from '../../services/api'
import { downloadProtectedFile, openProtectedFile } from '../../services/protectedFileService'

vi.mock('../../services/protectedFileService', () => ({
  openProtectedFile: vi.fn(async () => {}),
  downloadProtectedFile: vi.fn(async () => {}),
}))

describe('ProtectedFileActions', () => {
  let preview: Window

  beforeEach(() => {
    vi.clearAllMocks()
    preview = {
      location: { href: '' },
      opener: window,
      close: vi.fn(),
    } as unknown as Window
    vi.spyOn(window, 'open').mockReturnValue(preview)
  })

  afterEach(() => {
    vi.restoreAllMocks()
  })

  it('uses buttons rather than protected API anchors', () => {
    render(
      <ProtectedFileActions
        files={[{
          id: 1,
          name: 'Supporting Documents.pdf',
          url: '/api/v1/department-head/reports/12/files/1',
          download_url: '/api/v1/department-head/reports/12/files/1?download=1',
        }]}
      />,
    )

    expect(screen.queryByRole('link')).not.toBeInTheDocument()
    expect(screen.getByRole('button', { name: 'View' })).toBeInTheDocument()
    expect(screen.getByRole('button', { name: 'Download' })).toBeInTheDocument()
  })

  it('opens the tab synchronously, then downloads through the shared service', async () => {
    const user = userEvent.setup()
    render(
      <ProtectedFileActions
        files={[{
          id: 1,
          name: 'Annex.pdf',
          url: '/reports/12/files/1',
          download_url: '/reports/12/files/1?download=1',
        }]}
      />,
    )

    await user.click(screen.getByRole('button', { name: 'View' }))
    await user.click(screen.getByRole('button', { name: 'Download' }))

    expect(window.open).toHaveBeenCalledWith('', '_blank')
    expect(openProtectedFile).toHaveBeenCalledWith('/reports/12/files/1', preview)
    expect(downloadProtectedFile).toHaveBeenCalledWith('/reports/12/files/1?download=1', 'Annex.pdf')
  })

  it('renders a readable error when the session has expired', async () => {
    const user = userEvent.setup()
    vi.mocked(openProtectedFile).mockRejectedValueOnce(
      new ApiError('Your session has expired. Please sign in again to open this attachment.', 401),
    )
    render(
      <ProtectedFileActions
        files={[{ id: 1, name: 'Report.pdf', url: '/reports/12/files/1' }]}
      />,
    )

    await user.click(screen.getByRole('button', { name: 'View' }))

    await waitFor(() => {
      expect(screen.getByRole('alert')).toHaveTextContent('Your session has expired')
    })
  })
})
