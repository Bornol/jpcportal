import { API_BASE_URL, ApiError, ensureCsrfToken } from './api'

/** How long an object URL stays alive for a PDF opened in a new tab. */
const VIEW_URL_LIFETIME_MS = 60_000

const FILE_ACCEPT =
  'application/pdf,application/msword,application/vnd.openxmlformats-officedocument.wordprocessingml.document,' +
  'application/vnd.ms-excel,application/vnd.openxmlformats-officedocument.spreadsheetml.sheet,' +
  'image/png,image/jpeg,image/gif,text/plain,application/octet-stream'

/**
 * Backend routes are exposed with the `/api/v1` prefix by Laravel, while this
 * client already owns that prefix. Accept both forms so callers can pass the
 * URL returned by the API verbatim or a module-relative path.
 */
function apiPath(path: string): string {
  const withoutApiPrefix = path.replace(/^\/?api\/v1\//, '')
  return `/${withoutApiPrefix.replace(/^\/+/, '')}`
}

function sessionMessage(status: number, payload: { message?: unknown } | null, fallback: string): string {
  if (status === 401) {
    return 'Your session has expired. Please sign in again to open this attachment.'
  }
  if (payload && typeof payload.message === 'string' && payload.message.trim()) {
    return payload.message
  }
  if (status === 404) {
    return 'The requested attachment could not be found.'
  }
  return fallback
}

/**
 * Fetch a protected attachment through the same Sanctum cookie context used by
 * every other API call. The response is a real file stream, not the JSON
 * envelope, so it cannot go through `apiRequest`.
 */
export async function fetchProtectedFile(path: string): Promise<{ blob: Blob; filename: string }> {
  await ensureCsrfToken()

  let response: Response
  try {
    response = await fetch(`${API_BASE_URL}${apiPath(path)}`, {
      method: 'GET',
      credentials: 'include',
      headers: { Accept: FILE_ACCEPT },
      cache: 'no-store',
    })
  } catch {
    throw new ApiError('Unable to reach the JPC Portal API', 0)
  }

  if (!response.ok) {
    const payload = await response.json().catch(() => null)
    const message = sessionMessage(
      response.status,
      payload as { message?: unknown } | null,
      `Unable to open this attachment (status ${response.status}).`,
    )
    throw new ApiError(message, response.status, payload?.errors)
  }

  const disposition = response.headers.get('Content-Disposition') ?? ''
  const encoded = disposition.match(/filename\*=UTF-8''([^;]+)/i)
  const plain = disposition.match(/filename="?([^";]+)"?/i)
  const filename = encoded
    ? decodeURIComponent(encoded[1])
    : plain
      ? plain[1]
      : 'attachment'

  return { blob: await response.blob(), filename }
}

/**
 * Open a protected PDF/image in a browser tab from a temporary blob URL.
 *
 * A blank tab is opened synchronously from the click handler (before any
 * `await`) because browsers block pop-ups created after an async fetch. Pass
 * that tab in to preserve the user activation; the service opens one itself
 * when called from a non-React context.
 */
export async function openProtectedFile(path: string, targetWindow?: Window | null): Promise<void> {
  const preview = targetWindow === undefined ? window.open('', '_blank') : targetWindow

  if (!preview) {
    throw new ApiError('Your browser blocked the attachment tab. Please allow pop-ups and try again.', 0)
  }

  let objectUrl: string | null = null
  try {
    const { blob, filename } = await fetchProtectedFile(path)
    objectUrl = URL.createObjectURL(blob)

    // Embed the blob instead of top-level navigating to it: Electron and some
    // hardened browsers refuse blob: URL navigation from an opener window.
    preview.document.open()
    preview.document.write(
      '<!doctype html><html><head><meta charset="utf-8">' +
      '<style>html,body{margin:0;height:100%;background:#f3f4f6}embed{display:block;width:100%;height:100%}</style>' +
      '</head><body></body></html>',
    )
    preview.document.close()
    preview.document.title = filename

    const viewer = preview.document.createElement('embed')
    viewer.setAttribute('src', objectUrl)
    viewer.setAttribute('type', blob.type || 'application/pdf')
    viewer.setAttribute('width', '100%')
    viewer.setAttribute('height', '100%')
    ;(preview.document.body ?? preview.document.documentElement).appendChild(viewer)
    preview.opener = null

    // The PDF viewer needs time to finish streaming the blob; revoking earlier
    // can leave the viewer with a broken document.
    window.setTimeout(() => {
      if (objectUrl) URL.revokeObjectURL(objectUrl)
    }, VIEW_URL_LIFETIME_MS)
  } catch (error) {
    preview.close()
    if (objectUrl) URL.revokeObjectURL(objectUrl)
    throw error
  }
}

/** Download a protected attachment without ever navigating to the API URL. */
export async function downloadProtectedFile(path: string, fallbackFilename?: string): Promise<void> {
  const { blob, filename } = await fetchProtectedFile(path)
  const objectUrl = URL.createObjectURL(blob)

  try {
    const anchor = document.createElement('a')
    anchor.href = objectUrl
    anchor.download = fallbackFilename?.trim() || filename
    anchor.style.display = 'none'
    document.body.appendChild(anchor)
    anchor.click()
    anchor.remove()
  } finally {
    URL.revokeObjectURL(objectUrl)
  }
}
