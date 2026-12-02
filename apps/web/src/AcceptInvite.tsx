import { useState, type FormEvent } from 'react'
import { Link, useNavigate } from 'react-router-dom'
import { api, ApiError, type User } from './api'
import { useAuth } from './auth'
import { AuthLayout, Field, Splash, buttonClass, linkClass } from './ui'

export default function AcceptInvite() {
  const auth = useAuth()
  const navigate = useNavigate()
  // Fragment, not query: the token must not reach server logs.
  const params = new URLSearchParams(window.location.hash.slice(1))
  const token = params.get('token')
  const email = params.get('email')
  const [errors, setErrors] = useState<Record<string, string>>({})
  const [busy, setBusy] = useState(false)

  if (auth.loading || auth.error) return <Splash />
  if (!token || !email) {
    return (
      <AuthLayout title="Link not valid">
        <p className="text-center text-sm">This invitation link is incomplete. Ask for a new one.</p>
      </AuthLayout>
    )
  }
  const signedIn: User | null = auth.user

  async function accept(body: Record<string, unknown>) {
    setBusy(true)
    setErrors({})
    try {
      await api('/invitations/accept', 'POST', { token, email, ...body })
      await auth.refresh()
      navigate('/', { replace: true })
    } catch (err) {
      if (!(err instanceof ApiError)) return setErrors({ form: 'Could not reach the server.' })
      const fields = Object.fromEntries(Object.entries(err.errors).map(([k, v]) => [k === 'token' ? 'form' : k, v[0]]))
      setErrors(Object.keys(fields).length ? fields : { form: err.message })
    } finally {
      setBusy(false)
    }
  }

  function createAccount(e: FormEvent<HTMLFormElement>) {
    e.preventDefault()
    const f = new FormData(e.currentTarget)
    const password = String(f.get('password'))
    if (password.length < 12) return setErrors({ password: 'Use at least 12 characters.' })
    if (password !== f.get('password_confirmation')) return setErrors({ password_confirmation: 'Passwords do not match.' })
    void accept({ name: f.get('name'), password, password_confirmation: f.get('password_confirmation') })
  }

  if (signedIn) {
    const mine = signedIn.email.toLowerCase() === email.toLowerCase()
    return (
      <AuthLayout title="Join workspace" subtitle={email}>
        {mine ? (
          <>
            {errors.form && <p role="alert" className="mb-3 text-center text-xs text-red-700">{errors.form}</p>}
            <button className={buttonClass} disabled={busy} onClick={() => void accept({})}>Accept invitation</button>
          </>
        ) : (
          <p className="text-center text-sm">You are signed in as {signedIn.email}. Sign out to accept this invitation.</p>
        )}
      </AuthLayout>
    )
  }

  return (
    <AuthLayout title="Join workspace" subtitle={email}>
      <form onSubmit={createAccount} className="space-y-3">
        <Field label="Your name" name="name" autoComplete="name" required autoFocus error={errors.name} />
        <Field label="Password" name="password" type="password" autoComplete="new-password" required error={errors.password} />
        <Field label="Confirm password" name="password_confirmation" type="password" autoComplete="new-password" required error={errors.password_confirmation} />
        {errors.form && <p role="alert" className="text-xs text-red-700">{errors.form}</p>}
        <div className="pt-3">
          <button className={buttonClass} disabled={busy}>Create account</button>
        </div>
      </form>
      <p className="mt-5 text-center text-sm">
        Already have an account? <Link to="/login" className={linkClass}>Sign in</Link>, then open the link again.
      </p>
    </AuthLayout>
  )
}
