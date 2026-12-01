import { useRef, useState, type FormEvent, type ReactNode } from 'react'
import { Navigate, useLocation, useNavigate } from 'react-router-dom'
import { ApiError } from '../services/api'
import { useAuth } from '../auth/useAuth'
import { homePathForRole, PATHS } from '../routes/paths'
import { LOGIN_ROLES } from '../types/auth'
import type { UserProfile } from '../types/auth'

/**
 * An intended destination only wins when it is a real page. The site root and
 * the legacy /dashboard path are routing entry points, so the role home is used
 * instead to keep employees out of the generic foundation page.
 */
function landingPath(profile: UserProfile | null, from?: string): string {
  if (from && from !== '/' && from !== PATHS.dashboard) return from
  return homePathForRole(profile?.role ?? '')
}

function isValidEmail(value: string): boolean {
  return /^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(value.trim())
}

type LoginField = 'role' | 'email' | 'password'
type FieldErrors = Partial<Record<LoginField, string>>

function validateField(field: LoginField, value: string): string | undefined {
  if (field === 'role') {
    return value ? undefined : 'Please select your role.'
  }
  if (field === 'email') {
    if (!value.trim()) return 'Email address is required.'
    return isValidEmail(value) ? undefined : 'Please enter a valid email address.'
  }
  return value ? undefined : 'Password is required.'
}

/** Laravel sends validation messages as `{ field: ['message'] }`. */
function firstMessage(value: unknown): string | undefined {
  if (typeof value === 'string') return value
  if (Array.isArray(value)) return firstMessage(value[0])
  return undefined
}

function fieldErrorsFrom(details: unknown): FieldErrors {
  if (!details || typeof details !== 'object') return {}

  const source = details as Record<string, unknown>
  const errors: FieldErrors = {}
  ;(['role', 'email', 'password'] as const).forEach((field) => {
    const message = firstMessage(source[field])
    if (message) errors[field] = message
  })

  return errors
}

function FieldError({ id, children }: { id: string; children: ReactNode }) {
  return (
    <span className="auth-card__field-error" id={id} role="alert">
      <svg
        className="auth-card__field-error-icon"
        viewBox="0 0 20 20"
        width="14"
        height="14"
        fill="none"
        stroke="currentColor"
        strokeWidth="1.8"
        strokeLinecap="round"
        strokeLinejoin="round"
        aria-hidden="true"
        focusable="false"
      >
        <circle cx="10" cy="10" r="8" />
        <path d="M10 6v4.5" />
        <path d="M10 14h.01" />
      </svg>
      <span>{children}</span>
    </span>
  )
}

export default function LoginPage() {
  const { user, loading, error, login, clearError } = useAuth()
  const navigate = useNavigate()
  const location = useLocation()
  const [role, setRole] = useState('')
  const [email, setEmail] = useState('')
  const [password, setPassword] = useState('')
  const [showPassword, setShowPassword] = useState(false)
  const [submitting, setSubmitting] = useState(false)
  // State updates are not immediate enough to stop two clicks in the same tick.
  const submittingRef = useRef(false)
  const [fieldErrors, setFieldErrors] = useState<FieldErrors>({})
  // Account-state failures (for example a disabled account) have no field to mark.
  const [accountError, setAccountError] = useState<string | null>(null)

  const from = (location.state as { from?: { pathname: string } } | null)?.from?.pathname

  if (!loading && user) {
    return <Navigate to={landingPath(user, from)} replace />
  }

  function handleFieldChange(field: LoginField, value: string) {
    setAccountError(null)
    if (error) clearError()
    setFieldErrors((previous) => {
      if (!previous[field]) return previous
      const next = validateField(field, value)
      if (next === previous[field]) return previous
      return { ...previous, [field]: next }
    })
  }

  function validate(): boolean {
    const errors: FieldErrors = {}
    const roleError = validateField('role', role)
    const emailError = validateField('email', email)
    const passwordError = validateField('password', password)

    if (roleError) errors.role = roleError
    if (emailError) errors.email = emailError
    if (passwordError) errors.password = passwordError

    setFieldErrors(errors)
    return Object.keys(errors).length === 0
  }

  async function handleSubmit(event: FormEvent<HTMLFormElement>) {
    event.preventDefault()
    if (submittingRef.current) {
      return
    }
    if (error) clearError()
    setAccountError(null)
    if (!validate()) {
      return
    }

    submittingRef.current = true
    setSubmitting(true)
    try {
      const profile = await login(email.trim(), password, role)
      navigate(landingPath(profile, from), { replace: true })
    } catch (e) {
      // Keep the email for correction, but never leave a rejected password behind.
      setPassword('')
      const structured = fieldErrorsFrom(e instanceof ApiError ? e.details : undefined)
      if (Object.keys(structured).length > 0) {
        setFieldErrors(structured)
      } else {
        setAccountError(e instanceof ApiError && e.message ? e.message : 'Unable to sign in right now.')
      }
    } finally {
      submittingRef.current = false
      setSubmitting(false)
    }
  }

  return (
    <div className="auth-page">
      <form className="auth-card" onSubmit={handleSubmit} noValidate autoComplete="on">
        <div className="auth-card__brand">
          <img 
            src="/logo.png" 
            alt="JPC Logo" 
            className="auth-card__logo" 
          />
          <div className="auth-card__brand-text">
            <span className="auth-card__brand-mark">JPC</span>
            <span className="auth-card__brand-name">Portal</span>
          </div>
        </div>

        <div className="auth-card__header">
          <h1 className="auth-card__title">Sign in</h1>
          <p className="auth-card__subtitle">Employee Progress Monitoring System</p>
        </div>

        {accountError && (
          <div className="auth-card__error" role="alert" aria-live="assertive">
            <svg
              className="auth-card__error-icon"
              viewBox="0 0 20 20"
              width="18"
              height="18"
              fill="none"
              stroke="currentColor"
              strokeWidth="1.8"
              strokeLinecap="round"
              strokeLinejoin="round"
              aria-hidden="true"
              focusable="false"
            >
              <circle cx="10" cy="10" r="8" />
              <path d="M10 6v4.5" />
              <path d="M10 14h.01" />
            </svg>
            <span>{accountError}</span>
          </div>
        )}

        <div className="auth-card__field">
          <label htmlFor="login-role">Role</label>
          <div className="auth-card__input-wrap auth-card__input-wrap--select">
            <svg
              className="auth-card__input-icon"
              viewBox="0 0 16 16"
              width="16"
              height="16"
              fill="none"
              stroke="currentColor"
              strokeWidth="1.6"
              strokeLinecap="round"
              strokeLinejoin="round"
              aria-hidden="true"
              focusable="false"
            >
              <circle cx="8" cy="5.2" r="2.6" />
              <path d="M3.2 13.4a4.8 4.8 0 0 1 9.6 0" />
            </svg>
            <select
              id="login-role"
              name="role"
              className={fieldErrors.role ? 'has-error' : ''}
              required
              value={role}
              onChange={(e) => {
                setRole(e.target.value)
                handleFieldChange('role', e.target.value)
              }}
              aria-invalid={fieldErrors.role ? 'true' : 'false'}
              aria-describedby={fieldErrors.role ? 'login-role-error' : undefined}
            >
              <option value="" disabled>
                Select your role
              </option>
              {LOGIN_ROLES.map((option) => (
                <option key={option.value} value={option.value}>
                  {option.label}
                </option>
              ))}
            </select>
          </div>
          {fieldErrors.role && (
            <FieldError id="login-role-error">{fieldErrors.role}</FieldError>
          )}
        </div>

        <div className="auth-card__field">
          <label htmlFor="login-email">Email</label>
          <div className="auth-card__input-wrap">
            <svg
              className="auth-card__input-icon"
              viewBox="0 0 16 16"
              width="16"
              height="16"
              fill="none"
              stroke="currentColor"
              strokeWidth="1.6"
              strokeLinecap="round"
              strokeLinejoin="round"
              aria-hidden="true"
              focusable="false"
            >
              <rect x="2.2" y="3.8" width="11.6" height="8.4" rx="1.6" />
              <path d="m2.6 4.4 5.4 4.2 5.4-4.2" />
            </svg>
            <input
              id="login-email"
              type="email"
              name="email"
              autoComplete="email"
              inputMode="email"
              required
              placeholder="you@example.com"
              value={email}
              className={fieldErrors.email ? 'has-error' : ''}
              onChange={(e) => {
                setEmail(e.target.value)
                handleFieldChange('email', e.target.value)
              }}
              aria-invalid={fieldErrors.email ? 'true' : 'false'}
              aria-describedby={fieldErrors.email ? 'login-email-error' : undefined}
            />
          </div>
          {fieldErrors.email && (
            <FieldError id="login-email-error">{fieldErrors.email}</FieldError>
          )}
        </div>

        <div className="auth-card__field">
          <label htmlFor="login-password">Password</label>
          <div className="auth-card__input-wrap">
            <svg
              className="auth-card__input-icon"
              viewBox="0 0 16 16"
              width="16"
              height="16"
              fill="none"
              stroke="currentColor"
              strokeWidth="1.6"
              strokeLinecap="round"
              strokeLinejoin="round"
              aria-hidden="true"
              focusable="false"
            >
              <rect x="3" y="7" width="10" height="6.2" rx="1.6" />
              <path d="M5 7V5a3 3 0 0 1 6 0v2" />
            </svg>
            <input
              id="login-password"
              type={showPassword ? 'text' : 'password'}
              name="password"
              autoComplete="current-password"
              required
              value={password}
              className={fieldErrors.password ? 'has-error' : ''}
              onChange={(e) => {
                setPassword(e.target.value)
                handleFieldChange('password', e.target.value)
              }}
              aria-invalid={fieldErrors.password ? 'true' : 'false'}
              aria-describedby={fieldErrors.password ? 'login-password-error' : undefined}
            />
            <button
              type="button"
              className="auth-card__toggle"
              onClick={() => setShowPassword((v) => !v)}
              aria-label={showPassword ? 'Hide password' : 'Show password'}
              aria-pressed={showPassword}
            >
              {showPassword ? 'Hide' : 'Show'}
            </button>
          </div>
          {fieldErrors.password && (
            <FieldError id="login-password-error">{fieldErrors.password}</FieldError>
          )}
        </div>

        <button
          type="submit"
          className="auth-card__submit"
          disabled={submitting}
          aria-busy={submitting}
        >
          {submitting && <span className="auth-card__spinner" aria-hidden="true" />}
          {submitting ? 'Signing in…' : 'Sign in'}
        </button>
      </form>
    </div>
  )
}
