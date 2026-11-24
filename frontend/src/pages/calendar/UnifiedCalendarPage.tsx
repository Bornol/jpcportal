import { UnifiedSchoolCalendar } from '../../components/calendar'
import { useAuth } from '../../auth/useAuth'

const SUBTITLES: Record<string, string> = {
  admin: 'Create and manage school events, holidays and meetings. Tasks and announcements flow in automatically.',
  hr: 'School-wide events and holidays plus the HR activities you manage. Employee schedules follow your permissions.',
  department_head: 'Your department’s schedules, meetings and task deadlines alongside school-wide events and holidays.',
  employee: 'Your assigned tasks and deadlines, plus school-wide events, holidays, authorized meetings and announcements.',
}

/**
 * Thin page wrapper around the one shared calendar component. All four role
 * routes render this page; nothing about the calendar itself is role-specific.
 */
export default function UnifiedCalendarPage() {
  const { user } = useAuth()
  return <UnifiedSchoolCalendar subtitle={SUBTITLES[user?.role ?? '']} />
}
