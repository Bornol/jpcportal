import { act, fireEvent, render, screen, waitFor } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { MemoryRouter, Route, Routes, useLocation } from 'react-router-dom'
import { afterEach, describe, expect, it, vi } from 'vitest'
import { AuthProvider } from '../auth/AuthProvider'
import LoginPage from '../pages/LoginPage'
import type { UserProfile } from '../types/auth'

const LOGIN_FAILED_MESSAGE = 'Login failed. Please correct the highlighted fields.'
const INACTIVE_ACCOUNT_MESSAGE = 'This account is inactive or disabled. Please contact your administrator for assistance.'

const FIELD_MESSAGES = {
  roleMissing: 'Please select your role.',
  roleMismatch: 'Your account does not have this role.',
  emailMissing: 'Email address is required.',
  emailInvalid: 'Please enter a valid email address.',
  emailNotFound: 'Email address not found.',
  passwordMissing: 'Password is required.',
  passwordIncorrect: 'Incorrect password. Please try again.',
}

const profile: UserProfile = {
  id: 1,
  name: 'JPC Administrator',
  email: 'admin@jpc.local',
  status: 'active',
  role: 'admin',
  permissions: ['dashboard.view', 'settings.view'],
  last_login_at: null,
}

const employeeProfile: UserProfile = {
  id: 2,
  name: 'Ana Santos',
  email: 'employee@jpc.local',
  status: 'active',
  role: 'employee',
  employee_id: 4,
  permissions: ['dashboard.view', 'tasks.view', 'reports.view'],
  last_login_at: null,
}

const departmentHeadProfile: UserProfile = {
  ...profile,
  id: 3,
  name: 'Ben Reyes',
  email: 'depthead@jpc.local',
  role: 'department_head',
}

function json(payload: unknown, status = 200) {
  return {
    ok: status >= 200 && status < 300,
    status,
    json: async () => payload,
  }
}

function deferred<T>() {
  let resolve!: (value: T) => void
  const promise = new Promise<T>((done) => {
    resolve = done
  })
  return { promise, resolve }
}

function stubApi(
  meStatus: number,
  loginStatus: number,
  sessionProfile: UserProfile = profile,
  loginMessage = LOGIN_FAILED_MESSAGE,
  errors?: Record<string, string[]>,
) {
  vi.stubGlobal(
    'fetch',
    vi.fn((input: RequestInfo | URL) => {
      const url = String(input)
      if (url.includes('/auth/me')) {
        return Promise.resolve(
          meStatus === 200
            ? json({ success: true, message: 'Authenticated user', data: sessionProfile })
            : json({ success: false, message: 'Unauthenticated' }, meStatus),
        )
      }
      if (url.includes('/auth/login')) {
        if (loginStatus === 200) {
          return Promise.resolve(
            json({ success: true, message: 'Login successful', data: sessionProfile }),
          )
        }
        const payload: Record<string, unknown> = { success: false, message: loginMessage }
        if (errors) payload.errors = errors
        return Promise.resolve(json(payload, loginStatus))
      }
      if (url.includes('/sanctum/csrf-cookie')) {
        return Promise.resolve(json({}, 204))
      }
      return Promise.resolve(json({ success: true, message: 'ok', data: null }))
    }),
  )
}

/** Reads the message rendered directly below one login field. */
function fieldError(field: 'Role' | 'Email' | 'Password'): HTMLElement | null {
  const input = screen.getByLabelText(field)
  const wrapper = input.closest('.auth-card__field') as HTMLElement | null
  return wrapper?.querySelector('.auth-card__field-error') ?? null
}

function renderLogin() {
  return render(
    <MemoryRouter>
      <AuthProvider>
        <LoginPage />
      </AuthProvider>
    </MemoryRouter>,
  )
}

function PathnameProbe() {
  const { pathname } = useLocation()
  return <p>landed on {pathname}</p>
}

/**
 * Renders the real login page with a catch-all route so the post-login
 * destination is observable: an employee must never be sent to /dashboard.
 */
function renderLoginWithRoutes() {
  return render(
    <MemoryRouter initialEntries={['/login']}>
      <AuthProvider>
        <Routes>
          <Route path="/login" element={<LoginPage />} />
          <Route path="*" element={<PathnameProbe />} />
        </Routes>
      </AuthProvider>
    </MemoryRouter>,
  )
}

async function signIn(
  user: ReturnType<typeof userEvent.setup>,
  opts?: Partial<{ role: string; email: string; password: string }>,
) {
  const role = opts?.role ?? 'admin'
  const email = opts?.email ?? 'someone@jpc.local'
  const password = opts?.password ?? 'P@ssw0rd2026'

  await user.selectOptions(screen.getByLabelText('Role'), role)
  await user.type(screen.getByLabelText('Email'), email)
  await user.type(screen.getByLabelText('Password'), password)
  await user.click(screen.getByRole('button', { name: 'Sign in' }))
}

describe('LoginPage', () => {
  afterEach(() => {
    vi.unstubAllGlobals()
  })

  it('renders the sign-in form', async () => {
    stubApi(401, 200)
    renderLogin()

    expect(await screen.findByRole('heading', { name: 'Sign in' })).toBeInTheDocument()
    expect(screen.getByLabelText('Role')).toBeInTheDocument()
    expect(screen.getByLabelText('Email')).toBeInTheDocument()
    expect(screen.getByLabelText('Password')).toBeInTheDocument()
    expect(screen.getByRole('button', { name: 'Sign in' })).toBeInTheDocument()
    expect(screen.getByText('Employee Progress Monitoring System')).toBeInTheDocument()
  })

  it('submits credentials and signs the user in', async () => {
    stubApi(401, 200)
    const user = userEvent.setup()
    renderLogin()

    await screen.findByRole('heading', { name: 'Sign in' })
    await user.selectOptions(screen.getByLabelText('Role'), 'admin')
    await user.type(screen.getByLabelText('Email'), 'admin@jpc.local')
    await user.type(screen.getByLabelText('Password'), 'P@ssw0rd2026')
    await user.click(screen.getByRole('button', { name: 'Sign in' }))

    await waitFor(() => {
      expect(screen.queryByRole('heading', { name: 'Sign in' })).not.toBeInTheDocument()
    })
  })

  it('shows an incorrect-password error only under Password and clears only the password', async () => {
    stubApi(401, 401, profile, LOGIN_FAILED_MESSAGE, {
      password: [FIELD_MESSAGES.passwordIncorrect],
    })
    const user = userEvent.setup()
    renderLogin()

    await screen.findByRole('heading', { name: 'Sign in' })
    await signIn(user, { email: 'admin@jpc.local', password: 'wrong' })

    expect(await screen.findByText(FIELD_MESSAGES.passwordIncorrect)).toBeInTheDocument()
    expect(fieldError('Password')).toHaveTextContent(FIELD_MESSAGES.passwordIncorrect)
    expect(fieldError('Email')).toBeNull()
    expect(fieldError('Role')).toBeNull()
    expect(screen.queryByText(LOGIN_FAILED_MESSAGE)).not.toBeInTheDocument()
    expect(screen.getByLabelText('Email')).toHaveValue('admin@jpc.local')
    expect(screen.getByLabelText('Password')).toHaveValue('')
    expect(screen.getByLabelText('Role')).toHaveValue('admin')
    expect(screen.getByLabelText('Password')).toHaveClass('has-error')
    expect(screen.getByLabelText('Email')).not.toHaveClass('has-error')
  })

  it('shows a separate account-state message for a disabled account without marking a field', async () => {
    stubApi(401, 403, profile, INACTIVE_ACCOUNT_MESSAGE)
    const user = userEvent.setup()
    renderLogin()

    await screen.findByRole('heading', { name: 'Sign in' })
    await signIn(user)

    expect(await screen.findByRole('alert')).toHaveTextContent(INACTIVE_ACCOUNT_MESSAGE)
    expect(fieldError('Role')).toBeNull()
    expect(fieldError('Email')).toBeNull()
    expect(fieldError('Password')).toBeNull()
    expect(screen.getByLabelText('Email')).toHaveValue('someone@jpc.local')
    expect(screen.getByLabelText('Password')).toHaveValue('')
  })

  it('redirects already-authenticated visitors to the dashboard of their role', async () => {
    stubApi(200, 200)
    renderLoginWithRoutes()

    expect(await screen.findByText('landed on /admin/dashboard')).toBeInTheDocument()
  })

  it('sends an employee who signs in to the employee dashboard', async () => {
    stubApi(401, 200, employeeProfile)
    const user = userEvent.setup()
    renderLoginWithRoutes()

    await screen.findByRole('heading', { name: 'Sign in' })
    await signIn(user, { role: 'employee' })

    // Regression guard: employees used to land on the generic /dashboard page.
    expect(await screen.findByText('landed on /employee/dashboard')).toBeInTheDocument()
  })

  it('keeps a department head on the department head dashboard', async () => {
    stubApi(401, 200, departmentHeadProfile)
    const user = userEvent.setup()
    renderLoginWithRoutes()

    await screen.findByRole('heading', { name: 'Sign in' })
    await signIn(user, { role: 'department_head' })

    expect(
      await screen.findByText('landed on /department-head/dashboard'),
    ).toBeInTheDocument()
  })

  it('offers every system role and preselects none', async () => {
    stubApi(401, 200)
    renderLogin()

    const roleSelect = (await screen.findByLabelText('Role')) as HTMLSelectElement
    const options = Array.from(roleSelect.options).map((option) => option.text)

    expect(options).toEqual([
      'Select your role',
      'Admin',
      'HR',
      'Department Head',
      'Employee',
    ])
    expect(roleSelect.value).toBe('')
  })

  it('does not offer the Dean role', async () => {
    stubApi(401, 200)
    renderLogin()

    const roleSelect = (await screen.findByLabelText('Role')) as HTMLSelectElement
    const values = Array.from(roleSelect.options).map((option) => option.value)

    expect(values).not.toContain('dean')
    expect(Array.from(roleSelect.options).map((option) => option.text)).not.toContain('Dean')
  })

  it('requires a role before it contacts the API', async () => {
    stubApi(401, 200)
    const user = userEvent.setup()
    renderLogin()

    await screen.findByRole('heading', { name: 'Sign in' })
    await user.type(screen.getByLabelText('Email'), 'admin@jpc.local')
    await user.type(screen.getByLabelText('Password'), 'P@ssw0rd2026')
    await user.click(screen.getByRole('button', { name: 'Sign in' }))

    expect(await screen.findByText(FIELD_MESSAGES.roleMissing)).toBeInTheDocument()
    expect(fieldError('Role')).toHaveTextContent(FIELD_MESSAGES.roleMissing)
    expect(fieldError('Email')).toBeNull()
    expect(fieldError('Password')).toBeNull()

    const calls = (globalThis.fetch as ReturnType<typeof vi.fn>).mock.calls.map((call) =>
      String(call[0]),
    )
    expect(calls.some((url) => url.includes('/auth/login'))).toBe(false)
  })

  it('sends the selected role with the credentials', async () => {
    stubApi(401, 200)
    const user = userEvent.setup()
    renderLogin()

    await screen.findByRole('heading', { name: 'Sign in' })
    await signIn(user, { role: 'hr', email: 'hr@jpc.local', password: 'P@ssw0rd2026' })

    await waitFor(() => {
      const calls = (globalThis.fetch as ReturnType<typeof vi.fn>).mock.calls
      const loginCall = calls.find((call) => String(call[0]).includes('/auth/login'))
      expect(loginCall).toBeDefined()
      const init = (loginCall as [RequestInfo | URL, RequestInit])[1]
      const body = JSON.parse(String(init.body))
      expect(body).toMatchObject({
        role: 'hr',
        email: 'hr@jpc.local',
        password: 'P@ssw0rd2026',
      })
    })
  })

  it('shows a role-mismatch error only under Role', async () => {
    stubApi(401, 401, profile, LOGIN_FAILED_MESSAGE, {
      role: [FIELD_MESSAGES.roleMismatch],
    })
    const user = userEvent.setup()
    renderLogin()

    await screen.findByRole('heading', { name: 'Sign in' })
    await signIn(user, { role: 'employee', email: 'admin@jpc.local' })

    expect(await screen.findByText(FIELD_MESSAGES.roleMismatch)).toBeInTheDocument()
    expect(fieldError('Role')).toHaveTextContent(FIELD_MESSAGES.roleMismatch)
    expect(fieldError('Email')).toBeNull()
    expect(fieldError('Password')).toBeNull()
    expect(screen.getByLabelText('Role')).toHaveClass('has-error')
    expect(screen.getByLabelText('Email')).not.toHaveClass('has-error')
    expect(screen.getByRole('heading', { name: 'Sign in' })).toBeInTheDocument()
  })

  it('toggles password visibility without clearing the value', async () => {
    stubApi(401, 200)
    const user = userEvent.setup()
    renderLogin()

    await screen.findByRole('heading', { name: 'Sign in' })
    const password = screen.getByLabelText('Password')
    await user.type(password, 'secret1234')

    expect(password).toHaveAttribute('type', 'password')

    await user.click(screen.getByRole('button', { name: 'Show password' }))
    expect(screen.getByLabelText('Password')).toHaveAttribute('type', 'text')
    expect(screen.getByLabelText('Password')).toHaveValue('secret1234')

    await user.click(screen.getByRole('button', { name: 'Hide password' }))
    expect(screen.getByLabelText('Password')).toHaveAttribute('type', 'password')
  })

  it('reports missing email and password under their own fields before submitting', async () => {
    stubApi(401, 200)
    const user = userEvent.setup()
    renderLogin()

    await screen.findByRole('heading', { name: 'Sign in' })
    await user.selectOptions(screen.getByLabelText('Role'), 'admin')
    await user.click(screen.getByRole('button', { name: 'Sign in' }))

    expect(await screen.findByText(FIELD_MESSAGES.emailMissing)).toBeInTheDocument()
    expect(screen.getByText(FIELD_MESSAGES.passwordMissing)).toBeInTheDocument()
    expect(fieldError('Email')).toHaveTextContent(FIELD_MESSAGES.emailMissing)
    expect(fieldError('Password')).toHaveTextContent(FIELD_MESSAGES.passwordMissing)
    expect(fieldError('Role')).toBeNull()
  })

  it('reports an invalid email format under Email before submitting', async () => {
    stubApi(401, 200)
    const user = userEvent.setup()
    renderLogin()

    await screen.findByRole('heading', { name: 'Sign in' })
    await user.selectOptions(screen.getByLabelText('Role'), 'admin')
    await user.type(screen.getByLabelText('Email'), 'not-an-email')
    await user.type(screen.getByLabelText('Password'), 'P@ssw0rd2026')
    await user.click(screen.getByRole('button', { name: 'Sign in' }))

    expect(await screen.findByText(FIELD_MESSAGES.emailInvalid)).toBeInTheDocument()
    expect(fieldError('Email')).toHaveTextContent(FIELD_MESSAGES.emailInvalid)
    expect(fieldError('Password')).toBeNull()
    expect(screen.getByLabelText('Email')).toHaveClass('has-error')
  })

  it('shows a nonexistent-email error only under Email', async () => {
    stubApi(401, 401, profile, LOGIN_FAILED_MESSAGE, {
      email: [FIELD_MESSAGES.emailNotFound],
    })
    const user = userEvent.setup()
    renderLogin()

    await screen.findByRole('heading', { name: 'Sign in' })
    await signIn(user, { email: 'missing@jpc.local' })

    expect(await screen.findByText(FIELD_MESSAGES.emailNotFound)).toBeInTheDocument()
    expect(fieldError('Email')).toHaveTextContent(FIELD_MESSAGES.emailNotFound)
    expect(fieldError('Password')).toBeNull()
    expect(fieldError('Role')).toBeNull()
    expect(screen.getByLabelText('Email')).toHaveClass('has-error')
    expect(screen.getByLabelText('Password')).not.toHaveClass('has-error')
  })

  it('clears a field error as soon as the user corrects that field', async () => {
    stubApi(401, 200)
    const user = userEvent.setup()
    renderLogin()

    await screen.findByRole('heading', { name: 'Sign in' })
    await user.click(screen.getByRole('button', { name: 'Sign in' }))

    expect(await screen.findByText(FIELD_MESSAGES.roleMissing)).toBeInTheDocument()
    await user.selectOptions(screen.getByLabelText('Role'), 'admin')
    expect(screen.queryByText(FIELD_MESSAGES.roleMissing)).not.toBeInTheDocument()

    expect(screen.getByText(FIELD_MESSAGES.emailMissing)).toBeInTheDocument()
    await user.type(screen.getByLabelText('Email'), 'admin@jpc.local')
    expect(screen.queryByText(FIELD_MESSAGES.emailMissing)).not.toBeInTheDocument()

    expect(screen.getByText(FIELD_MESSAGES.passwordMissing)).toBeInTheDocument()
    await user.type(screen.getByLabelText('Password'), 'P@ssw0rd2026')
    expect(screen.queryByText(FIELD_MESSAGES.passwordMissing)).not.toBeInTheDocument()
  })

  it('shows a loading state and ignores duplicate submissions while signing in', async () => {
    const gate = deferred<Response>()
    vi.stubGlobal(
      'fetch',
      vi.fn((input: RequestInfo | URL) => {
        const url = String(input)
        if (url.includes('/auth/me')) {
          return Promise.resolve(json({ success: false, message: 'Unauthenticated' }, 401))
        }
        if (url.includes('/sanctum/csrf-cookie')) {
          return Promise.resolve(json({}, 204))
        }
        if (url.includes('/auth/login')) {
          return gate.promise
        }
        return Promise.resolve(json({ success: true, message: 'ok', data: null }))
      }),
    )

    const view = renderLogin()
    await screen.findByRole('heading', { name: 'Sign in' })
    const user = userEvent.setup()
    await user.selectOptions(screen.getByLabelText('Role'), 'admin')
    await user.type(screen.getByLabelText('Email'), 'admin@jpc.local')
    await user.type(screen.getByLabelText('Password'), 'P@ssw0rd2026')

    fireEvent.click(screen.getByRole('button', { name: 'Sign in' }))

    const busyButton = screen.getByRole('button', { name: 'Signing in…' })
    expect(busyButton).toBeDisabled()
    expect(busyButton).toHaveAttribute('aria-busy', 'true')
    expect(view.container.querySelector('.auth-card__spinner')).not.toBeNull()

    const form = busyButton.closest('form') as HTMLFormElement
    fireEvent.submit(form)
    fireEvent.submit(form)

    await act(async () => {
      gate.resolve(json({
        success: true,
        message: 'Login successful',
        data: profile,
      }) as Response)
      await gate.promise
    })

    await waitFor(() => {
      expect(screen.queryByRole('heading', { name: 'Sign in' })).not.toBeInTheDocument()
    })

    const loginCalls = (globalThis.fetch as ReturnType<typeof vi.fn>).mock.calls.filter(
      ([input]) => String(input).includes('/auth/login'),
    )
    expect(loginCalls).toHaveLength(1)
  })
})