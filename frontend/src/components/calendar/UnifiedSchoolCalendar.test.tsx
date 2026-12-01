import { render, screen, waitFor, within } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { MemoryRouter } from 'react-router-dom'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { UnifiedSchoolCalendar } from './UnifiedSchoolCalendar'

const authState = vi.hoisted(() => ({
  role: 'admin' as string,
}))

vi.mock('../../auth/useAuth', () => ({
  useAuth: () => ({
    user: {
      id: 1,
      name: 'Test User',
      email: 'test@jpc.local',
      status: 'active',
      role: authState.role,
      permissions: ['calendar.view', 'calendar.manage'],
    },
    loading: false,
    error: null,
    login: vi.fn(),
    logout: vi.fn(),
    clearError: vi.fn(),
  }),
}))

function json(payload: unknown) {
  return { ok: true, status: 200, json: async () => payload }
}

const TODAY = new Date()
const iso = (day: number) =>
  `${TODAY.getFullYear()}-${String(TODAY.getMonth() + 1).padStart(2, '0')}-${String(day).padStart(2, '0')}`

const events = [
  {
    id: 'event-1',
    source: 'event',
    category: 'school_event',
    category_label: 'School Event',
    title: 'Foundation Day',
    description: 'Institution-wide celebration.',
    start_date: iso(12),
    end_date: null,
    start_time: null,
    end_time: null,
    all_day: true,
    location: 'Main gym',
    organizer: 'Admin Office',
    employee: null,
    department: null,
    department_id: null,
    status: 'published',
    priority: null,
    related_task_id: null,
    link: null,
    editable: true,
    can_delete: true,
    detail: { audience_type: 'all', created_by: 'Admin' },
  },
  {
    id: 'task-9-deadline',
    source: 'task',
    category: 'task_deadline',
    category_label: 'Task Deadline',
    title: 'Submit faculty report',
    description: 'Monthly report.',
    start_date: iso(14),
    end_date: null,
    start_time: null,
    end_time: null,
    all_day: true,
    location: null,
    organizer: 'Academic Department',
    employee: 'Maria Santos',
    department: 'Academic',
    department_id: 2,
    status: 'in_progress',
    priority: 'high',
    progress: 40,
    submission_status: 'not_submitted',
    assignment_start_date: iso(3),
    assignment_due_date: iso(14),
    task_start_date: iso(2),
    task_due_date: iso(14),
    task_status: 'in_progress',
    completed_at: null,
    related_task_id: 9,
    link: '/tasks/9',
    editable: false,
    can_delete: false,
    detail: {},
  },
]

const filterOptions = {
  groups: {},
  categories: {},
  departments: [
    { id: 1, name: 'Academic' },
    { id: 2, name: 'Administration' },
  ],
  employees: [],
  statuses: ['published', 'in_progress'],
  priorities: ['low', 'medium', 'high', 'urgent'],
  can_manage: true,
  manageable_categories: ['school_event', 'regular_holiday', 'meeting', 'department_activity'],
}

function stubCalendar(canManage = true) {
  vi.stubGlobal(
    'fetch',
    vi.fn(() =>
      Promise.resolve(
        json({
          success: true,
          message: 'ok',
          data: {
            events,
            meta: { from: iso(1), to: iso(28), count: events.length, timezone: 'UTC' },
            filters: { ...filterOptions, can_manage: canManage },
          },
        }),
      ),
    ),
  )
}

function renderCalendar() {
  return render(
    <MemoryRouter>
      <UnifiedSchoolCalendar />
    </MemoryRouter>,
  )
}

describe('UnifiedSchoolCalendar', () => {
  beforeEach(() => {
    authState.role = 'admin'
  })

  afterEach(() => {
    vi.unstubAllGlobals()
  })

  it('loads real events from the unified API into the month grid', async () => {
    stubCalendar()
    renderCalendar()

    await waitFor(() => expect(screen.getAllByText('Foundation Day').length).toBeGreaterThan(0))
    expect(screen.getAllByText('Submit faculty report').length).toBeGreaterThan(0)
    expect(screen.getAllByText('School Events').length).toBeGreaterThan(0)
    expect(screen.getAllByText('Holidays').length).toBeGreaterThan(0)
  })

  it('filters the grid by category group', async () => {
    stubCalendar()
    renderCalendar()

    await waitFor(() => expect(screen.getAllByText('Foundation Day').length).toBeGreaterThan(0))
    await userEvent.click(screen.getByRole('button', { name: /^Holidays/ }))

    expect(screen.queryByText('Foundation Day')).toBeNull()
  })

  it('shows task start, deadline and status in the shared details modal', async () => {
    stubCalendar()
    renderCalendar()

    await waitFor(() => expect(screen.getAllByText('Submit faculty report').length).toBeGreaterThan(0))
    await userEvent.click(screen.getAllByText('Submit faculty report')[0])

    const dialog = await screen.findByRole('dialog', { name: 'Submit faculty report' })
    expect(within(dialog).getByText('Task start')).toBeInTheDocument()
    expect(within(dialog).getByText('Task deadline')).toBeInTheDocument()
    expect(within(dialog).getByText('High priority')).toBeInTheDocument()
    expect(within(dialog).getByText('Not Submitted')).toBeInTheDocument()
    expect(within(dialog).getByText('Recorded progress')).toBeInTheDocument()
    expect(within(dialog).getByText('40%')).toBeInTheDocument()
    expect(within(dialog).getByText('Related task')).toBeInTheDocument()
    expect(within(dialog).getByText('Task #9')).toBeInTheDocument()
    // Task events are read-only in the calendar; writes happen in the task module.
    expect(within(dialog).queryByRole('button', { name: /Edit/ })).toBeNull()
  })

  it('shows management controls only when the API grants calendar.manage', async () => {
    authState.role = 'employee'
    stubCalendar(false)
    renderCalendar()

    await waitFor(() => expect(screen.getAllByText('Foundation Day').length).toBeGreaterThan(0))
    expect(screen.queryByRole('button', { name: /New event/ })).toBeNull()
  })

  it('renders week, day and agenda views from the same data', async () => {
    stubCalendar()
    renderCalendar()

    await waitFor(() => expect(screen.getAllByText('Foundation Day').length).toBeGreaterThan(0))

    await userEvent.click(screen.getByRole('tab', { name: 'Agenda' }))
    expect(screen.getByText('Foundation Day')).toBeInTheDocument()

    await userEvent.click(screen.getByRole('tab', { name: 'Day' }))
    expect(screen.getByText('Nothing scheduled on this day.')).toBeInTheDocument()

    await userEvent.click(screen.getByRole('tab', { name: 'Week' }))
    expect(screen.getAllByText('No events.').length).toBeGreaterThan(0)
  })
})
