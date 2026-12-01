import { describe, expect, it } from 'vitest'
import {
  CALENDAR_GROUPS,
  CATEGORY_GROUP_MEMBERS,
  groupForCategory,
  matchesGroup,
  styleForCategory,
} from './calendarConfig'
import type { CalendarEventItem } from '../../services/calendarService'

function event(category: string): CalendarEventItem {
  return {
    id: 'event-1',
    source: 'event',
    category,
    category_label: category,
    title: 'Sample',
    description: null,
    start_date: '2026-11-20',
    end_date: null,
    start_time: null,
    end_time: null,
    all_day: true,
    location: null,
    organizer: null,
    employee: null,
    department: null,
    department_id: null,
    status: 'published',
    priority: null,
    link: null,
    editable: false,
    can_delete: false,
  }
}

describe('calendarConfig', () => {
  it('exposes every filter group required by the specification', () => {
    expect(CALENDAR_GROUPS.map(group => group.key)).toEqual([
      'all',
      'school',
      'holidays',
      'tasks',
      'meetings',
      'announcements',
      'academic',
      'hr',
      'department',
    ])
  })

  it('keeps the mandated colour families for each category', () => {
    expect(styleForCategory('school_event').hex).toBe('#3b82f6')
    expect(styleForCategory('regular_holiday').hex).toBe('#ef4444')
    expect(styleForCategory('special_holiday').hex).toBe('#ef4444')
    expect(styleForCategory('task').hex).toBe('#22c55e')
    expect(styleForCategory('task_start').hex).toBe('#34d399')
    expect(styleForCategory('task_deadline').hex).toBe('#16a34a')
    expect(styleForCategory('meeting').hex).toBe('#a855f7')
    expect(styleForCategory('announcement').hex).toBe('#f97316')
    expect(styleForCategory('academic_activity').hex).toBe('#06b6d4')
    expect(styleForCategory('hr_activity').hex).toBe('#ec4899')
    expect(styleForCategory('department_activity').hex).toBe('#14b8a6')
  })

  it('routes employee tasks, starts and deadlines into the tasks group', () => {
    expect(CATEGORY_GROUP_MEMBERS.tasks).toEqual(
      expect.arrayContaining(['task', 'task_start', 'task_deadline']),
    )
    expect(groupForCategory('task')).toBe('tasks')
    expect(matchesGroup(event('task'), 'tasks')).toBe(true)
    expect(matchesGroup(event('task'), 'meetings')).toBe(false)
  })

  it('falls back to a neutral style for an unknown category', () => {
    expect(styleForCategory('unexpected_category').key).toBe('other')
  })
})
