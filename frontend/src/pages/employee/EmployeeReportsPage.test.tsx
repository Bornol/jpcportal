import { render, screen, waitFor } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { MemoryRouter } from 'react-router-dom'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import EmployeeReportsPage from './EmployeeReportsPage'
import { getMyReports } from '../../services/employeePortalService'

vi.mock('../../services/employeePortalService', () => ({
  getMyReports: vi.fn(),
}))

describe('EmployeeReportsPage filters', () => {
  beforeEach(() => {
    vi.mocked(getMyReports).mockResolvedValue({
      success: true,
      message: 'ok',
      data: { reports: [], meta: null },
    } as never)
  })

  afterEach(() => {
    vi.clearAllMocks()
  })

  it('clears the search filter when Reset is clicked', async () => {
    const user = userEvent.setup()
    render(
      <MemoryRouter>
        <EmployeeReportsPage />
      </MemoryRouter>,
    )

    await waitFor(() => expect(getMyReports).toHaveBeenCalled())
    const search = screen.getByPlaceholderText('Search title, type, or period')
    await user.type(search, 'Report')
    await user.click(screen.getByRole('button', { name: 'Search' }))

    await waitFor(() => {
      expect(vi.mocked(getMyReports).mock.calls.at(-1)?.[0]).toMatchObject({ search: 'Report' })
    })

    await user.click(screen.getByRole('button', { name: 'Reset' }))

    await waitFor(() => {
      expect(vi.mocked(getMyReports).mock.calls.at(-1)?.[0]).toMatchObject({ page: 1 })
    })
    const last = vi.mocked(getMyReports).mock.calls.at(-1)?.[0]
    expect(last?.search).toBeUndefined()
    expect(search).toHaveValue('')
  })
})
