import { useState, type FormEvent } from 'react'
import { Link, useNavigate } from 'react-router-dom'
import { AuthLayout, Field, buttonClass, linkClass } from './ui'

export default function CreateAccount() {
  const navigate = useNavigate()
  const [error, setError] = useState('')

  function open(e: FormEvent<HTMLFormElement>) {
    e.preventDefault()
    try {
      const url = new URL(String(new FormData(e.currentTarget).get('link')).trim())
      if (url.pathname !== '/accept-invite' || !url.hash.includes('token=')) throw new Error()
      navigate(`/accept-invite${url.hash}`)
    } catch {
      setError('That is not an invitation link.')
    }
  }

  return (
    <AuthLayout title="Create account" subtitle="stillup is invite-only. Ask a workspace admin to invite you, then open the link in your email.">
      <form onSubmit={open} className="space-y-3">
        <Field label="Paste your invitation link" name="link" required error={error} />
        <div className="pt-3">
          <button className={buttonClass}>Continue</button>
        </div>
      </form>
      <p className="mt-5 text-center text-sm">
        <Link to="/login" className={linkClass}>Back to sign in</Link>
      </p>
    </AuthLayout>
  )
}
