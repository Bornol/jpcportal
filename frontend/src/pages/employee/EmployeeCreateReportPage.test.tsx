import { fireEvent, render, screen, waitFor } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { MemoryRouter, Route, Routes } from 'react-router-dom'
import { afterEach, describe, expect, it, vi } from 'vitest'
import EmployeeCreateReportPage from './EmployeeCreateReportPage'

function json(payload: unknown, status = 200) {
  return {
    ok: status >= 200 && status < 300,
    status,
    json: async () => payload,
  }
}

function stubApi(options: { createStatus?: number; createPayload?: unknown } = {}) {
  vi.stubGlobal(
    'fetch',
    vi.fn((input: RequestInfo | URL) => {
      const url = String(input)
      if (url.includes('/employee/tasks')) {
        return Promise.resolve(
          json({
            success: true,
            message: 'ok',
            data: {
              tasks: [{ id: 12, task_id: 34, title: 'Q3 Performance Report', status: 'assigned' }],
              meta: { current_page: 1, last_page: 1, per_page: 15, total: 1 },
              summary: {
                total_tasks: 1,
                completed_tasks: 0,
                pending_tasks: 1,
                in_progress_tasks: 0,
                submitted_tasks: 0,
                overdue_tasks: 0,
                completion_rate: 0,
              },
            },
          }),
        )
      }
      if (url.includes('/employee/reports') && url.includes('/submit')) {
        return Promise.resolve(json({ success: true, message: 'Submitted', data: { report: { id: 99, status: 'submitted' } } }))
      }
      if (url.includes('/employee/reports')) {
        return Promise.resolve(
          json(
            options.createPayload ?? { success: true, message: 'Draft saved', data: { report: { id: 99, status: 'draft' } } },
            options.createStatus ?? 200,
          ),
        )
      }
      return Promise.resolve(json({ success: true, message: 'ok', data: null }))
    }),
  )
}

function renderCreatePage() {
  return render(
    <MemoryRouter initialEntries={['/employee/reports/create']}>
      <Routes>
        <Route path="/employee/reports/create" element={<EmployeeCreateReportPage />} />
        <Route path="/employee/reports" element={<div>EMPLOYEE REPORTS LIST</div>} />
      </Routes>
    </MemoryRouter>,
  )
}

async function selectTask(user: ReturnType<typeof userEvent.setup>) {
  const taskSelect = await screen.findByRole('combobox')
  // The option value must be the real task id (34), not the assignment id (12).
  await user.selectOptions(taskSelect, '34')
  return taskSelect
}

async function fillRequiredReportFields(_user?: ReturnType<typeof userEvent.setup>) {
  fireEvent.change(screen.getByPlaceholderText('Enter report title...'), { target: { value: 'Nov 2026 weekly report' } })
  fireEvent.change(screen.getByPlaceholderText('e.g. Weekly Report'), { target: { value: 'Weekly Report' } })
  fireEvent.change(screen.getByPlaceholderText('e.g. Nov 1–7, 2026'), { target: { value: 'Nov 1–7, 2026' } })
  fireEvent.change(screen.getByPlaceholderText('Summarize the work covered by this report.'), { target: { value: 'Covered weekly teaching tasks.' } })
  fireEvent.change(screen.getByPlaceholderText('List accomplishments achieved during the reporting period.'), { target: { value: 'Completed exam preparation.' } })
  fireEvent.change(screen.getByPlaceholderText('List tasks completed, with outcomes where relevant.'), { target: { value: 'Prepared examination materials.' } })
  fireEvent.change(screen.getByPlaceholderText('Describe blockers, risks, or issues encountered.'), { target: { value: 'No blockers.' } })
  fireEvent.change(screen.getByPlaceholderText('Describe planned actions for the next period.'), { target: { value: 'Print and review the exams.' } })
}

describe('EmployeeCreateReportPage (GCS §38 report submission)', () => {
  afterEach(() => {
    vi.unstubAllGlobals()
  })

  it('loads the employee tasks into the task selector with the real task id as value', async () => {
    stubApi()
    renderCreatePage()

    const select = screen.getByRole('combobox')
    await waitFor(() => {
      expect(screen.getByRole('option', { name: 'Q3 Performance Report' })).toBeInTheDocument()
    })
    expect(select).toHaveValue('')
    expect(screen.getByRole('option', { name: 'Q3 Performance Report' })).toHaveAttribute('value', '34')
  })

  it('blocks saving a draft without a task and title', async () => {
    stubApi()
    const user = userEvent.setup()
    renderCreatePage()

    await screen.findByRole('combobox')
    await user.click(screen.getByRole('button', { name: 'Save Draft' }))

    expect(await screen.findByText('Task and title are required.')).toBeInTheDocument()
  })

  it('saves a draft for a selected task and then submits it through the confirmation dialog', async () => {
    stubApi()
    const user = userEvent.setup()
    renderCreatePage()

    await selectTask(user)
    await fillRequiredReportFields(user)
    await user.click(screen.getByRole('button', { name: 'Save Draft' }))

    expect(await screen.findByText(/Draft saved \(Report #99\)/)).toBeInTheDocument()

    await user.click(screen.getByRole('button', { name: 'Submit Report' }))
    expect(await screen.findByRole('heading', { name: 'Submit Report?' })).toBeInTheDocument()
    await user.click(screen.getByRole('button', { name: 'Yes, Submit' }))

    expect(await screen.findByText('EMPLOYEE REPORTS LIST')).toBeInTheDocument()
  })

  it('submits a valid report with no file attachments and sends the real task id', async () => {
    stubApi()
    const user = userEvent.setup()
    renderCreatePage()

    await selectTask(user)
    await fillRequiredReportFields(user)
    // Deliberately leave "Optional File Attachments" empty.
    await user.click(screen.getByRole('button', { name: 'Submit Report' }))
    await user.click(await screen.findByRole('button', { name: 'Yes, Submit' }))

    expect(await screen.findByText('EMPLOYEE REPORTS LIST')).toBeInTheDocument()

    const createCall = vi.mocked(fetch).mock.calls.find(
      ([input, init]) =>
        String(input).endsWith('/employee/reports') && (init as RequestInit | undefined)?.method === 'POST',
    )
    const body = (createCall?.[1] as RequestInit | undefined)?.body

    expect(typeof body).toBe('string')
    const parsed = JSON.parse(body as string)
    expect(parsed.task_id).toBe(34)
    expect(parsed).not.toHaveProperty('attachments')
  })

  it('shows field-specific messages and keeps the form data when required fields are missing', async () => {
    stubApi()
    const user = userEvent.setup()
    renderCreatePage()

    await selectTask(user)
    await user.type(screen.getByPlaceholderText('Enter report title...'), 'Nov 2026 weekly report')
    await user.click(screen.getByRole('button', { name: 'Submit Report' }))
    await user.click(await screen.findByRole('button', { name: 'Yes, Submit' }))

    expect(await screen.findByText('Report type is required.')).toBeInTheDocument()
    expect(screen.getByText('Next plans are required.')).toBeInTheDocument()
    expect(screen.getByPlaceholderText('Enter report title...')).toHaveValue('Nov 2026 weekly report')

    const submitCalls = vi
      .mocked(fetch)
      .mock.calls.filter(([input]) => String(input).includes('/employee/reports'))
    expect(submitCalls).toHaveLength(0)
  })

  it('shows the actual server validation message and preserves the entered data', async () => {
    stubApi({
      createStatus: 422,
      createPayload: {
        message: 'You are not assigned to this task.',
        errors: { task_id: ['You are not assigned to this task.'] },
      },
    })
    const user = userEvent.setup()
    renderCreatePage()

    await selectTask(user)
    await fillRequiredReportFields(user)
    await user.click(screen.getByRole('button', { name: 'Submit Report' }))
    await user.click(await screen.findByRole('button', { name: 'Yes, Submit' }))

    const messages = await screen.findAllByText('You are not assigned to this task.')
    expect(messages.length).toBeGreaterThan(0)
    expect(screen.getByPlaceholderText('Enter report title...')).toHaveValue('Nov 2026 weekly report')
    expect(screen.getByPlaceholderText('Describe planned actions for the next period.')).toHaveValue(
      'Print and review the exams.',
    )
    expect(screen.queryByText('EMPLOYEE REPORTS LIST')).not.toBeInTheDocument()
  })

  it('keeps the draft when the submission confirmation is cancelled', async () => {
    stubApi()
    const user = userEvent.setup()
    renderCreatePage()

    await selectTask(user)
    await user.type(screen.getByPlaceholderText('Enter report title...'), 'Q3 Performance Report')
    await user.click(screen.getByRole('button', { name: 'Save Draft' }))
    await screen.findByText(/Draft saved/)

    await user.click(screen.getByRole('button', { name: 'Submit Report' }))
    await user.click(screen.getByRole('button', { name: 'Cancel' }))

    expect(screen.queryByRole('heading', { name: 'Submit Report?' })).not.toBeInTheDocument()
    expect(screen.getByText(/Draft saved \(Report #99\)/)).toBeInTheDocument()
  })
})