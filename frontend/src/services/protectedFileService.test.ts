import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { ApiError } from './api'
import { downloadProtectedFile, fetchProtectedFile, openProtectedFile } from './protectedFileService'

function response(overrides: Partial<Response> = {}) {
  return {
    ok: true,
    status: 200,
    headers: new Headers({ 'Content-Disposition': 'inline; filename="Report.pdf"' }),
    blob: async () => new Blob(['%PDF-1.4'], { type: 'application/pdf' }),
    json: async () => null,
    ...overrides,
  } as Response
}

function errorResponse(status: number, message: string) {
  return response({
    ok: false,
    status,
    json: async () => ({ success: false, message }),
  })
}

function previewWindow() {
  const embed = { setAttribute: vi.fn() }
  const document = {
    open: vi.fn(),
    write: vi.fn(),
    close: vi.fn(),
    title: '',
    createElement: vi.fn(() => embed),
    body: { appendChild: vi.fn() },
    documentElement: { appendChild: vi.fn() },
  }

  return {
    location: { href: 'about:blank' },
    opener: window,
    close: vi.fn(),
    document,
    embed,
  } as unknown as Window & {
    location: { href: string }
    close: ReturnType<typeof vi.fn>
    document: typeof document
    embed: typeof embed
  }
}

describe('protected report attachment service', () => {
  const createObjectURL = vi.fn(() => 'blob:jpc-report')
  const revokeObjectURL = vi.fn()

  beforeEach(() => {
    vi.clearAllMocks()
    document.cookie = 'XSRF-TOKEN=test-token; path=/'
    vi.useFakeTimers()
    Object.defineProperty(URL, 'createObjectURL', { configurable: true, value: createObjectURL })
    Object.defineProperty(URL, 'revokeObjectURL', { configurable: true, value: revokeObjectURL })
    vi.stubGlobal('fetch', vi.fn(async () => response()))
  })

  afterEach(() => {
    vi.runOnlyPendingTimers()
    vi.useRealTimers()
    vi.restoreAllMocks()
    vi.unstubAllGlobals()
    Reflect.deleteProperty(URL, 'createObjectURL')
    Reflect.deleteProperty(URL, 'revokeObjectURL')
    document.cookie = 'XSRF-TOKEN=; Max-Age=0; path=/'
  })

  it('fetches through the API client with session credentials and returns a blob', async () => {
    const { blob, filename } = await fetchProtectedFile('/api/v1/department-head/reports/12/files/1')

    expect(fetch).toHaveBeenCalledWith('/api/v1/department-head/reports/12/files/1', expect.objectContaining({
      method: 'GET',
      credentials: 'include',
      cache: 'no-store',
    }))
    expect(blob.type).toBe('application/pdf')
    expect(filename).toBe('Report.pdf')
  })

  it('embeds the authenticated blob in the tab opened by the click handler', async () => {
    const preview = previewWindow()
    const open = vi.spyOn(window, 'open').mockReturnValue(preview)

    await openProtectedFile('/department-head/reports/12/files/1')

    expect(open).toHaveBeenCalledWith('', '_blank')
    expect(createObjectURL).toHaveBeenCalledTimes(1)
    expect(preview.document.write).toHaveBeenCalledWith(expect.stringContaining('<!doctype html>'))
    expect(preview.document.createElement).toHaveBeenCalledWith('embed')
    expect(preview.embed.setAttribute).toHaveBeenCalledWith('src', 'blob:jpc-report')
    expect(preview.embed.setAttribute).toHaveBeenCalledWith('type', 'application/pdf')
    expect(preview.document.body.appendChild).toHaveBeenCalledWith(preview.embed)
    expect(preview.document.title).toBe('Report.pdf')
    expect(preview.opener).toBeNull()
    expect(preview.location.href).toBe('about:blank')
    expect(revokeObjectURL).not.toHaveBeenCalled()

    vi.advanceTimersByTime(60_000)
    expect(revokeObjectURL).toHaveBeenCalledWith('blob:jpc-report')
  })

  it('reuses an explicitly supplied preview window', async () => {
    const preview = previewWindow()
    const open = vi.spyOn(window, 'open')

    await openProtectedFile('/reports/12/files/1', preview)

    expect(open).not.toHaveBeenCalled()
    expect(preview.document.body.appendChild).toHaveBeenCalledWith(preview.embed)
  })

  it('downloads the blob and revokes its object URL immediately', async () => {
    const click = vi.spyOn(HTMLAnchorElement.prototype, 'click').mockImplementation(() => {})

    await downloadProtectedFile('/api/v1/employee/reports/9/files/4', 'Fallback.pdf')

    const anchorClick = click.mock.instances[0] as HTMLAnchorElement
    expect(anchorClick.download).toBe('Fallback.pdf')
    expect(anchorClick.href).toBe('blob:jpc-report')
    expect(revokeObjectURL).toHaveBeenCalledWith('blob:jpc-report')
  })

  it('closes the preview tab and shows an understandable error on a 401', async () => {
    vi.stubGlobal('fetch', vi.fn(async () => errorResponse(401, 'Unauthenticated')))
    const preview = previewWindow()
    const open = vi.spyOn(window, 'open').mockReturnValue(preview)

    await expect(openProtectedFile('/reports/12/files/1')).rejects.toMatchObject({
      status: 401,
      message: 'Your session has expired. Please sign in again to open this attachment.',
    } satisfies Partial<ApiError>)
    expect(open).toHaveBeenCalledWith('', '_blank')
    expect(preview.close).toHaveBeenCalledTimes(1)
    expect(createObjectURL).not.toHaveBeenCalled()
  })

  it('surfaces the backend message for 403 and 404 responses', async () => {
    vi.stubGlobal('fetch', vi.fn(async () => errorResponse(403, 'Report does not belong to your department.')))
    await expect(fetchProtectedFile('/reports/12/files/1')).rejects.toMatchObject({
      status: 403,
      message: 'Report does not belong to your department.',
    })

    vi.stubGlobal('fetch', vi.fn(async () => errorResponse(404, 'Attachment file not found.')))
    await expect(fetchProtectedFile('/reports/12/files/1')).rejects.toMatchObject({
      status: 404,
      message: 'Attachment file not found.',
    })
  })

  it('rejects a blocked popup before making any request', async () => {
    const open = vi.spyOn(window, 'open').mockReturnValue(null)

    await expect(openProtectedFile('/reports/12/files/1')).rejects.toMatchObject({
      status: 0,
      message: 'Your browser blocked the attachment tab. Please allow pop-ups and try again.',
    })
    expect(open).toHaveBeenCalledWith('', '_blank')
    expect(fetch).not.toHaveBeenCalled()
  })
})
