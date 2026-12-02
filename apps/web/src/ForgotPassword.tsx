import { useState, type FormEvent } from 'react'
import { Link } from 'react-router-dom'
import { api, ApiError } from './api'
import { AuthLayout, Field, buttonClass, linkClass } from './ui'

export default function ForgotPassword() {
  const [state, setState] = useState<{ sent: boolean; error: string; busy: boolean }>({ sent: false, error: '', busy: false })

  async function submit(e: FormEvent<HTMLFormElement>) {
    e.preventDefault()
    setState({ sent: false, error: '', busy: true })
    try {
      await api('/auth/forgot-password', 'POST', { email: new FormData(e.currentTarget).get('email') })
      setState({ sent: true, error: '', busy: false })
    } catch (err) {
      setState({ sent: false, busy: false, error: err instanceof ApiError ? (err.errors.email?.[0] ?? err.message) : 'Could not reach the server.' })
    }
  }

  return (
    <AuthLayout title="Reset password" subtitle="We’ll email you a link to choose a new one.">
      {state.sent ? (
        <p role="status" className="text-center text-sm">If that email has an account, a reset link is on its way.</p>
      ) : (
        <form onSubmit={submit} className="space-y-3">
          <Field label="Email" name="email" type="email" autoComplete="username" required autoFocus error={state.error} />
          <div className="pt-3">
            <button className={buttonClass} disabled={state.busy}>Send reset link</button>
          </div>
        </form>
      )}
      <p className="mt-5 text-center text-sm">
        <Link to="/login" className={linkClass}>Back to sign in</Link>
      </p>
    </AuthLayout>
  )
}
