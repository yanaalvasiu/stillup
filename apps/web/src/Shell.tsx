import { Link, Navigate, Outlet, useNavigate } from 'react-router-dom'
import { api } from './api'
import { useAuth } from './auth'

export default function Shell() {
  const auth = useAuth()
  const navigate = useNavigate()

  if (auth.loading) return <p className="p-8 text-sm text-neutral-500" role="status">Loading…</p>
  if (!auth.installed) return <Navigate to="/setup" replace />
  if (!auth.user) return <Navigate to="/login" replace />
  const { user } = auth

  async function signOut() {
    await api('/auth/logout', 'POST')
    await auth.refresh()
    navigate('/login', { replace: true })
  }

  return (
    <div className="min-h-screen">
      <header className="border-b border-neutral-200">
        <div className="mx-auto flex max-w-5xl items-center gap-4 px-4 py-3 text-sm">
          <Link to="/" className="flex items-center gap-2 font-semibold">
            <img src="/logo.png" alt="" className="size-6" />
            stillup
          </Link>
          <span className="text-neutral-500">{user.workspaces[0]?.name}</span>
          <nav className="ml-auto flex items-center gap-4">
            <Link to="/status" className="text-neutral-600 hover:text-neutral-900">Status page</Link>
            <span className="text-neutral-500">{user.email}</span>
            <button onClick={signOut} className="rounded-lg border border-neutral-300 px-3 py-1.5 font-medium hover:bg-neutral-50">Sign out</button>
          </nav>
        </div>
      </header>
      <main className="mx-auto max-w-5xl px-4 py-8">
        <Outlet />
      </main>
    </div>
  )
}
