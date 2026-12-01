import { useEffect } from 'react'
import { Link } from 'react-router-dom'
import {
  CalendarClock,
  ExternalLink,
  MapPin,
  Pencil,
  Trash2,
  User,
  X,
} from 'lucide-react'
import type { CalendarEventItem } from '../../services/calendarService'
import { styleForCategory } from './calendarConfig'
import {
  formatEventDate,
  formatTime,
  formatTimeRange,
  humanise,
  priorityTone,
  statusTone,
} from './calendarUtils'

/**
 * Shared event details modal. Tasks show their real start date, deadline,
 * completion date, status, submission status and priority straight from the
 * database — never a client-invented progress value.
 */
export function CalendarEventDetails({
  event,
  canManage,
  deleting,
  onClose,
  onEdit,
  onDelete,
}: {
  event: CalendarEventItem
  canManage: boolean
  deleting: boolean
  onClose: () => void
  onEdit: (event: CalendarEventItem) => void
  onDelete: (event: CalendarEventItem) => void
}) {
  const style = styleForCategory(event.category)
  const isTask = event.source === 'task' || event.source === 'report'
  const timeRange = formatTimeRange(event)

  useEffect(() => {
    const onKeyDown = (keyEvent: KeyboardEvent) => {
      if (keyEvent.key === 'Escape') onClose()
    }
    document.addEventListener('keydown', onKeyDown)
    return () => document.removeEventListener('keydown', onKeyDown)
  }, [onClose])

  return (
    <div
      role="dialog"
      aria-modal="true"
      aria-label={event.title}
      onClick={onClose}
      className="fixed inset-0 z-50 flex items-end justify-center bg-slate-900/50 backdrop-blur-sm sm:items-center sm:p-4"
    >
      <div
        onClick={clickEvent => clickEvent.stopPropagation()}
        className="max-h-[88vh] w-full overflow-y-auto rounded-t-2xl bg-white p-5 shadow-2xl sm:max-w-xl sm:rounded-2xl"
      >
        <div className="flex items-start justify-between gap-3">
          <span className={`inline-flex items-center gap-1.5 rounded-full px-2.5 py-1 text-[11px] font-bold ${style.chip}`}>
            <span className={`h-2 w-2 rounded-full ${style.dot}`} aria-hidden />
            {event.category_label}
          </span>
          <button
            type="button"
            onClick={onClose}
            aria-label="Close details"
            className="grid h-8 w-8 place-items-center rounded-lg text-slate-400 hover:bg-slate-100 hover:text-slate-700"
          >
            <X size={16} />
          </button>
        </div>

        <h2 className="mt-3 break-words text-lg font-bold text-slate-900">{event.title}</h2>

        <div className="mt-2 flex flex-wrap items-center gap-2">
          {event.status ? (
            <span className={`rounded-full px-2 py-0.5 text-[11px] font-semibold ${statusTone(event.status)}`}>
              {humanise(event.status)}
            </span>
          ) : null}
          {event.priority ? (
            <span className={`rounded-full px-2 py-0.5 text-[11px] font-semibold ${priorityTone(event.priority)}`}>
              {humanise(event.priority)} priority
            </span>
          ) : null}
          {event.source === 'task' ? (
            <span className="rounded-full bg-slate-100 px-2 py-0.5 text-[11px] font-semibold text-slate-600">
              {humanise(event.submission_status) || 'Submission not tracked'}
            </span>
          ) : null}
        </div>

        {event.description ? (
          <p className="mt-4 whitespace-pre-line break-words text-sm text-slate-700">{event.description}</p>
        ) : null}

        <dl className="mt-4 grid grid-cols-1 gap-x-4 gap-y-3 rounded-xl border border-line bg-mint-50 p-3 text-xs sm:grid-cols-2">
          <Detail label="Starts">
            {formatEventDate(event.start_date)}
            {event.start_time && !event.all_day ? ` · ${formatTime(event.start_time)}` : ''}
          </Detail>

          {event.end_date ? (
            <Detail label="Ends">
              {formatEventDate(event.end_date)}
              {event.end_time && !event.all_day ? ` · ${formatTime(event.end_time)}` : ''}
            </Detail>
          ) : null}

          {timeRange && !event.all_day ? <Detail label="Time">{timeRange}</Detail> : null}

          {event.location ? (
            <Detail label="Location" icon={<MapPin size={12} />}>{event.location}</Detail>
          ) : null}

          {event.organizer ? (
            <Detail label="Organizer" icon={<User size={12} />}>{event.organizer}</Detail>
          ) : null}

          {event.department ? <Detail label="Department">{event.department}</Detail> : null}
          {event.employee ? <Detail label="Assigned employee">{event.employee}</Detail> : null}

          {isTask ? (
            <>
              <Detail label="Task start" icon={<CalendarClock size={12} />}>
                {formatEventDate(event.assignment_start_date ?? event.task_start_date)}
              </Detail>
              <Detail label="Task deadline" icon={<CalendarClock size={12} />}>
                {formatEventDate(event.assignment_due_date ?? event.task_due_date)}
              </Detail>
              <Detail label="Completed">
                {event.completed_at ? formatEventDate(event.completed_at) : 'Not completed'}
              </Detail>
              <Detail label="Task status">{humanise(event.task_status ?? event.status)}</Detail>
              {event.progress !== null && event.progress !== undefined ? (
                <Detail label="Recorded progress">{Math.round(event.progress)}%</Detail>
              ) : null}
            </>
          ) : null}

          {event.related_task_id ? (
            <Detail label="Related task">Task #{event.related_task_id}</Detail>
          ) : null}

          {event.detail?.audience_type ? (
            <Detail label="Audience">
              {humanise(event.detail.audience_type)}
              {event.detail.audience_id ? ` · ${event.detail.audience_id}` : ''}
            </Detail>
          ) : null}

          {event.detail?.created_by ? (
            <Detail label="Created by">{event.detail.created_by}</Detail>
          ) : null}
        </dl>

        {event.attachments && event.attachments.length > 0 ? (
          <div className="mt-4">
            <h3 className="text-[11px] font-bold uppercase tracking-wider text-slate-500">Attachments</h3>
            <ul className="mt-1 space-y-1">
              {event.attachments.map(attachment => (
                <li key={attachment.url}>
                  <a
                    href={attachment.url}
                    target="_blank"
                    rel="noreferrer"
                    className="text-sm font-semibold text-jpc-600 hover:underline"
                  >
                    {attachment.name}
                  </a>
                </li>
              ))}
            </ul>
          </div>
        ) : null}

        <div className="mt-5 flex flex-col gap-2 sm:flex-row sm:items-center sm:justify-between">
          <div className="flex flex-wrap gap-2">
            {event.link ? (
              <Link
                to={event.link}
                onClick={onClose}
                className="inline-flex items-center justify-center gap-1.5 rounded-xl bg-jpc-600 px-4 py-2.5 text-sm font-semibold text-white hover:bg-jpc-700"
              >
                Open related record <ExternalLink size={14} />
              </Link>
            ) : null}
          </div>

          <div className="flex flex-wrap gap-2 sm:justify-end">
            {canManage && event.editable ? (
              <button
                type="button"
                onClick={() => onEdit(event)}
                className="inline-flex items-center gap-1.5 rounded-xl border border-line px-3 py-2.5 text-sm font-semibold text-slate-700 hover:bg-mint-100"
              >
                <Pencil size={14} /> Edit
              </button>
            ) : null}
            {canManage && event.can_delete ? (
              <button
                type="button"
                onClick={() => onDelete(event)}
                disabled={deleting}
                className="inline-flex items-center gap-1.5 rounded-xl border border-red-200 bg-red-50 px-3 py-2.5 text-sm font-semibold text-red-700 hover:bg-red-100 disabled:opacity-60"
              >
                <Trash2 size={14} /> {deleting ? 'Deleting…' : 'Delete'}
              </button>
            ) : null}
            <button
              type="button"
              onClick={onClose}
              className="rounded-xl bg-slate-100 px-4 py-2.5 text-sm font-semibold text-slate-700 hover:bg-slate-200"
            >
              Close
            </button>
          </div>
        </div>
      </div>
    </div>
  )
}

function Detail({
  label,
  icon,
  children,
}: {
  label: string
  icon?: React.ReactNode
  children: React.ReactNode
}) {
  return (
    <div>
      <dt className="flex items-center gap-1 font-semibold uppercase tracking-wider text-slate-400">
        {icon}
        {label}
      </dt>
      <dd className="mt-0.5 break-words text-slate-700">{children}</dd>
    </div>
  )
}
