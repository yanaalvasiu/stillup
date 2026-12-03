import { useEffect, useState } from 'react'
import { api, ApiError } from './api'
import { AuthLayout } from './ui'

/** Landing page for the links in subscription emails. The token is in the fragment so it stays out of server logs. */
export default function StatusSubscription() {
  const params = new URLSearchParams(window.location.hash.slice(1))
  const action = params.get('action')
  const token = params.get('token')
  const [msg, setMsg] = useState(action && token ? 'Working…' : 'This link is incomplete.')

  useEffect(() => {
    if (!token || (action !== 'confirm' && action !== 'unsubscribe')) return void setMsg('This link is incomplete.')
    api(`/status-subscriptions/${action}`, 'POST', { token })
      .then(() => setMsg(action === 'confirm' ? 'You are subscribed. We will email you about outages and when they are resolved.' : 'You are unsubscribed.'))
      .catch((err) => setMsg(err instanceof ApiError && err.status === 422 ? 'This link is not valid, or it was already used.' : 'Could not reach the server.'))
  }, [action, token])

  return (
    <AuthLayout title="Status updates">
      <p role="status" className="text-center text-sm">{msg}</p>
    </AuthLayout>
  )
}
