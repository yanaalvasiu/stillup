import { useState, type FormEvent } from 'react'
import { Link, useNavigate } from 'react-router-dom'
import { api, ApiError } from './api'
import { AuthLayout, Field, buttonClass, linkClass } from './ui'

export default function ResetPassword() {
  // Fragment, not query: the token must not reach server logs.
  const params = new URLSearchParams(window.location.hash.slice(1))
  const navigate = useNavigate()
  const token = params.get('token')
  const email = params.get('email')
  const [errors, setErrors] = useState<Record<string, string>>({})
  const [busy, setBusy] = useState(false)

  if (!token || !email) {
    return (
      <AuthLayout title="Link not valid">
        <p className="text-center text-sm">
          This reset link is incomplete. <Link to="/forgot-password" className={linkClass}>Request a new one</Link>.
        </p>
      </AuthLayout>
    )
  }

  async function submit(e: FormEvent<HTMLFormElement>) {
    e.preventDefault()
    const f = new FormData(e.currentTarget)
    const password = String(f.get('password'))
    const password_confirmation = String(f.get('password_confirmation'))
    if (password.length < 12) return setErrors({ password: 'Use at least 12 characters.' })
    if (password !== password_confirmation) return setErrors({ password_confirmation: 'Passwords do not match.' })
    setBusy(true)
    setErrors({})
    try {
      await api('/auth/reset-password', 'POST', { token, email, password, password_confirmation })
      navigate('/login', { replace: true })
    } catch (err) {
      if (!(err instanceof ApiError)) return setErrors({ password: 'Could not reach the server.' })
      setErrors(Object.fromEntries(Object.entries(err.errors).map(([k, v]) => [k === 'email' ? 'password' : k, v[0]])))
    } finally {
      setBusy(false)
    }
  }

  return (
    <AuthLayout title="Choose a new password" subtitle={email}>
      <form onSubmit={submit} className="space-y-3">
        <Field label="New password" name="password" type="password" autoComplete="new-password" required autoFocus error={errors.password} />
        <Field label="Confirm password" name="password_confirmation" type="password" autoComplete="new-password" required error={errors.password_confirmation} />
        <div className="pt-3">
          <button className={buttonClass} disabled={busy}>Update password</button>
        </div>
      </form>
    </AuthLayout>
  )
}
