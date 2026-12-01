import { useState } from 'react'
import { ApiError } from '../../services/api'
import { downloadProtectedFile, openProtectedFile } from '../../services/protectedFileService'

export interface ProtectedFileActionItem {
  id: number | string
  name: string
  url?: string | null
  download_url?: string | null
}

interface ProtectedFileActionsProps {
  files: ProtectedFileActionItem[]
  /** `inline` keeps the original Department Head chip layout; `list` is for compact rows. */
  layout?: 'inline' | 'list'
}

function readableError(error: unknown): string {
  if (error instanceof ApiError) {
    return error.message
  }
  return 'Unable to open this attachment. Please try again.'
}

/** Shared viewer/downloader for every protected report attachment. */
export default function ProtectedFileActions({ files, layout = 'inline' }: ProtectedFileActionsProps) {
  const [busyId, setBusyId] = useState<string | null>(null)
  const [error, setError] = useState<string | null>(null)

  const run = async (id: number | string, action: () => Promise<void>) => {
    setBusyId(String(id))
    setError(null)
    try {
      await action()
    } catch (err) {
      setError(readableError(err))
    } finally {
      setBusyId(null)
    }
  }

  if (files.length === 0) {
    return null
  }

  const containerClass = layout === 'list' ? 'space-y-2' : 'flex gap-2 flex-wrap'

  return (
    <div>
      <div className={containerClass}>
        {files.map((file) => {
          const busy = busyId === String(file.id)
          const viewPath = file.url
          const downloadPath = file.download_url ?? file.url

          return (
            <div
              key={file.id}
              className={
                layout === 'list'
                  ? 'flex items-center justify-between gap-3 rounded-lg border border-gray-200 px-3 py-2'
                  : 'flex items-center gap-3 flex-wrap rounded-xl border border-gray-200 bg-gray-50 px-3 py-2'
              }
            >
              <span className={`text-xs font-semibold text-gray-800 ${layout === 'list' ? '' : 'flex items-center gap-2'}`}>
                {layout === 'inline' && <span aria-hidden="true">📎</span>} {file.name}
              </span>
              <span className="flex items-center gap-3 print:hidden">
                {viewPath && (
                  <button
                    type="button"
                    disabled={busy}
                    onClick={() => {
                      // Open the tab synchronously so the browser preserves the
                      // user activation through the authenticated blob fetch.
                      const preview = window.open('', '_blank')
                      return run(file.id, () => openProtectedFile(viewPath, preview))
                    }}
                    className="text-xs font-semibold text-blue-600 hover:text-blue-800 underline disabled:opacity-50"
                  >
                    {busy ? 'Opening…' : 'View'}
                  </button>
                )}
                {downloadPath && (
                  <button
                    type="button"
                    disabled={busy}
                    onClick={() => run(file.id, () => downloadProtectedFile(downloadPath, file.name))}
                    className="text-xs font-semibold text-gray-600 hover:text-blue-600 underline disabled:opacity-50"
                  >
                    Download
                  </button>
                )}
              </span>
            </div>
          )
        })}
      </div>
      {error && (
        <p role="alert" className="mt-2 text-xs font-medium text-red-700">
          {error}
        </p>
      )}
    </div>
  )
}
