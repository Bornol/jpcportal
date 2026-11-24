import { CalendarDays, Plus, RefreshCw } from 'lucide-react'

/**
 * Shared calendar page header. Every role renders this exact header; only the
 * sub-title and the permission-gated "New event" button differ.
 */
export function CalendarHeader({
  title,
  subtitle,
  roleLabel,
  canManage,
  creating,
  onRefresh,
  onCreate,
}: {
  title?: string
  subtitle?: string
  roleLabel?: string
  canManage: boolean
  creating: boolean
  onRefresh: () => void
  onCreate: () => void
}) {
  return (
    <header className="flex flex-col gap-4 sm:flex-row sm:items-start sm:justify-between">
      <div className="min-w-0">
        <div className="flex flex-wrap items-center gap-2">
          <span className="grid h-10 w-10 place-items-center rounded-xl bg-jpc-600 text-white shadow-jpc">
            <CalendarDays size={20} />
          </span>
          <h1 className="text-2xl font-bold text-slate-900">{title ?? 'Unified School Calendar'}</h1>
          {roleLabel ? (
            <span className="rounded-full bg-mint-200 px-2.5 py-1 text-[11px] font-bold uppercase tracking-wider text-jpc-700">
              {roleLabel}
            </span>
          ) : null}
        </div>
        <p className="mt-1 text-sm text-slate-500">
          {subtitle ?? 'School events, holidays, tasks, meetings and announcements in one calendar.'}
        </p>
      </div>

      <div className="flex flex-wrap items-center gap-2">
        <button
          type="button"
          onClick={onRefresh}
          disabled={creating}
          className="inline-flex items-center gap-1.5 rounded-xl border border-line bg-white px-3 py-2 text-sm font-semibold text-slate-700 hover:bg-mint-100 disabled:opacity-60"
        >
          <RefreshCw size={15} /> Refresh
        </button>
        {canManage ? (
          <button
            type="button"
            onClick={onCreate}
            className="inline-flex items-center gap-1.5 rounded-xl bg-jpc-600 px-4 py-2 text-sm font-semibold text-white hover:bg-jpc-700"
          >
            <Plus size={16} /> New event
          </button>
        ) : null}
      </div>
    </header>
  )
}
