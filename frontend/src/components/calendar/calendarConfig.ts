import type { CalendarEventItem } from '../../services/calendarService'

/**
 * Single, centralised calendar colour + label configuration.
 *
 * Every role renders the same colours because every role imports this file —
 * there is deliberately no per-role palette.
 */

export interface CalendarCategoryStyle {
  key: string
  label: string
  group: CalendarGroupKey
  /** Compact chip inside date cells and agenda rows. */
  chip: string
  /** Rounded square/avatar container used by rows and the details modal. */
  container: string
  /** Solid dot for the legend. */
  dot: string
  /** Hex value, for charts/exports that cannot use Tailwind classes. */
  hex: string
}

export type CalendarGroupKey =
  | 'all'
  | 'school'
  | 'holidays'
  | 'tasks'
  | 'meetings'
  | 'announcements'
  | 'academic'
  | 'hr'
  | 'department'

export interface CalendarGroupStyle {
  key: CalendarGroupKey
  label: string
  dot: string
  hex: string
}

/** Fixed category palette required by the specification. */
export const CALENDAR_CATEGORY_STYLES: Record<string, CalendarCategoryStyle> = {
  school_event: {
    key: 'school_event',
    label: 'School Event',
    group: 'school',
    chip: 'bg-blue-100 text-blue-800 border border-blue-200',
    container: 'bg-blue-50 border-blue-200 text-blue-700',
    dot: 'bg-blue-500',
    hex: '#3b82f6',
  },
  regular_holiday: {
    key: 'regular_holiday',
    label: 'Regular Holiday',
    group: 'holidays',
    chip: 'bg-red-100 text-red-800 border border-red-200',
    container: 'bg-red-50 border-red-200 text-red-700',
    dot: 'bg-red-500',
    hex: '#ef4444',
  },
  special_holiday: {
    key: 'special_holiday',
    label: 'Special Non-Working Holiday',
    group: 'holidays',
    chip: 'bg-red-100 text-red-800 border border-red-200',
    container: 'bg-red-50 border-red-200 text-red-700',
    dot: 'bg-red-500',
    hex: '#ef4444',
  },
  task: {
    key: 'task',
    label: 'Employee Task',
    group: 'tasks',
    chip: 'bg-green-100 text-green-800 border border-green-200',
    container: 'bg-green-50 border-green-200 text-green-700',
    dot: 'bg-green-500',
    hex: '#22c55e',
  },
  task_start: {
    key: 'task_start',
    label: 'Task Start',
    group: 'tasks',
    chip: 'bg-emerald-50 text-emerald-800 border border-emerald-200',
    container: 'bg-emerald-50 border-emerald-200 text-emerald-700',
    dot: 'bg-emerald-400',
    hex: '#34d399',
  },
  task_deadline: {
    key: 'task_deadline',
    label: 'Task Deadline',
    group: 'tasks',
    chip: 'bg-green-100 text-green-800 border border-green-200',
    container: 'bg-green-50 border-green-200 text-green-700',
    dot: 'bg-green-600',
    hex: '#16a34a',
  },
  meeting: {
    key: 'meeting',
    label: 'Meeting',
    group: 'meetings',
    chip: 'bg-purple-100 text-purple-800 border border-purple-200',
    container: 'bg-purple-50 border-purple-200 text-purple-700',
    dot: 'bg-purple-500',
    hex: '#a855f7',
  },
  announcement: {
    key: 'announcement',
    label: 'Announcement',
    group: 'announcements',
    chip: 'bg-orange-100 text-orange-800 border border-orange-200',
    container: 'bg-orange-50 border-orange-200 text-orange-700',
    dot: 'bg-orange-500',
    hex: '#f97316',
  },
  academic_activity: {
    key: 'academic_activity',
    label: 'Academic Activity',
    group: 'academic',
    chip: 'bg-cyan-100 text-cyan-800 border border-cyan-200',
    container: 'bg-cyan-50 border-cyan-200 text-cyan-700',
    dot: 'bg-cyan-500',
    hex: '#06b6d4',
  },
  hr_activity: {
    key: 'hr_activity',
    label: 'HR Activity',
    group: 'hr',
    chip: 'bg-pink-100 text-pink-800 border border-pink-200',
    container: 'bg-pink-50 border-pink-200 text-pink-700',
    dot: 'bg-pink-500',
    hex: '#ec4899',
  },
  department_activity: {
    key: 'department_activity',
    label: 'Department Activity',
    group: 'department',
    chip: 'bg-teal-100 text-teal-800 border border-teal-200',
    container: 'bg-teal-50 border-teal-200 text-teal-700',
    dot: 'bg-teal-500',
    hex: '#14b8a6',
  },
  other: {
    key: 'other',
    label: 'Other Authorized Event',
    group: 'school',
    chip: 'bg-slate-100 text-slate-800 border border-slate-200',
    container: 'bg-slate-50 border-slate-200 text-slate-700',
    dot: 'bg-slate-500',
    hex: '#64748b',
  },
}

export const CALENDAR_CATEGORY_FALLBACK = CALENDAR_CATEGORY_STYLES.other

export const CALENDAR_GROUPS: CalendarGroupStyle[] = [
  { key: 'all', label: 'All Events', dot: 'bg-slate-500', hex: '#64748b' },
  { key: 'school', label: 'School Events', dot: 'bg-blue-500', hex: '#3b82f6' },
  { key: 'holidays', label: 'Holidays', dot: 'bg-red-500', hex: '#ef4444' },
  { key: 'tasks', label: 'Tasks', dot: 'bg-green-600', hex: '#16a34a' },
  { key: 'meetings', label: 'Meetings', dot: 'bg-purple-500', hex: '#a855f7' },
  { key: 'announcements', label: 'Announcements', dot: 'bg-orange-500', hex: '#f97316' },
  { key: 'academic', label: 'Academic Activities', dot: 'bg-cyan-500', hex: '#06b6d4' },
  { key: 'hr', label: 'HR Activities', dot: 'bg-pink-500', hex: '#ec4899' },
  { key: 'department', label: 'Department Activities', dot: 'bg-teal-500', hex: '#14b8a6' },
]

/** Category keys grouped by the toolbar filter they belong to. */
export const CATEGORY_GROUP_MEMBERS: Record<Exclude<CalendarGroupKey, 'all'>, string[]> = {
  school: ['school_event', 'other'],
  holidays: ['regular_holiday', 'special_holiday'],
  tasks: ['task_start', 'task_deadline', 'task'],
  meetings: ['meeting'],
  announcements: ['announcement'],
  academic: ['academic_activity'],
  hr: ['hr_activity'],
  department: ['department_activity'],
}

export function styleForCategory(category: string): CalendarCategoryStyle {
  return CALENDAR_CATEGORY_STYLES[category] ?? CALENDAR_CATEGORY_FALLBACK
}

export function groupForCategory(category: string): CalendarGroupKey {
  return styleForCategory(category).group
}

export function matchesGroup(event: CalendarEventItem, group: CalendarGroupKey): boolean {
  if (group === 'all') return true
  return CATEGORY_GROUP_MEMBERS[group]?.includes(event.category) ?? false
}

/** Categories an organiser may pick when creating/editing, in display order. */
export function creatableCategories(manageable: string[]): CalendarCategoryStyle[] {
  return manageable.map(key => styleForCategory(key)).filter(style => style.key !== 'other' || manageable.includes('other'))
}
