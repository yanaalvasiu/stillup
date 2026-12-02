import { useState, type FormEvent } from 'react'
import { Link, Navigate, useNavigate } from 'react-router-dom'
import { api, ApiError } from './api'
import { useAuth } from './auth'
import { AuthLayout, Field, Splash, buttonClass, linkClass } from './ui'

export default function Login() {
  const auth = useAuth()
  const navigate = useNavigate()
  const [error, setError] = useState('')
  const [busy, setBusy] = useState(false)

  if (auth.loading || auth.error) return <Splash />
  if (auth.user) return <Navigate to="/" replace />

  async function submit(e: FormEvent<HTMLFormElement>) {
    e.preventDefault()
    const f = new FormData(e.currentTarget)
    setBusy(true)
    setError('')
    try {
      await api('/auth/login', 'POST', { email: f.get('email'), password: f.get('password') })
      await auth.refresh()
      navigate('/', { replace: true })
    } catch (err) {
      setError(err instanceof ApiError ? (err.errors.email?.[0] ?? err.message) : 'Could not reach the server.')
    } finally {
      setBusy(false)
    }
  }

  return (
    <AuthLayout title="Sign in">
      <form onSubmit={submit} className="space-y-3">
        <Field label="Email" name="email" type="email" autoComplete="username" required autoFocus />
        <Field label="Password" name="password" type="password" autoComplete="current-password" required error={error} />
        <div className="pt-3">
          <button className={buttonClass} disabled={busy}>Sign in</button>
        </div>
      </form>
      <p className="mt-5 flex justify-center gap-4 text-sm">
        <Link to="/forgot-password" className={linkClass}>Forgot password?</Link>
        <Link to="/create-account" className={linkClass}>Create account</Link>
      </p>
    </AuthLayout>
  )
}
