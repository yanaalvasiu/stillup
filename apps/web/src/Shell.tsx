import { useEffect, useState } from 'react'
import { Link, Navigate, NavLink, Outlet, useNavigate } from 'react-router-dom'
import { AlertTriangle, Globe, LayoutDashboard, LogOut, Menu, Users, X, type LucideIcon } from 'lucide-react'
import { api } from './api'
import { useAuth } from './auth'
import { Splash } from './ui'

type Item = { to: string; label: string; icon: LucideIcon; end?: boolean }

function SidebarBody({ workspaceId, workspaceName, email, onNavigate, onClose, onSignOut }: {
  workspaceId: string
  workspaceName: string
  email: string
  onNavigate?: () => void
  onClose?: () => void
  onSignOut: () => void
}) {
  const items: Item[] = [
    { to: '/', label: 'Overview', icon: LayoutDashboard, end: true },
    { to: '/incidents', label: 'Incidents', icon: AlertTriangle },
    { to: `/status/${workspaceId}`, label: 'Status page', icon: Globe },
    { to: '/team', label: 'Team', icon: Users },
  ]
  return (
    <>
      <div className="flex items-center gap-2 px-4 pb-3 pt-4">
        <Link to="/" onClick={onNavigate} className="flex min-w-0 flex-1 items-center gap-2 font-semibold">
          <img src="/logo.png" alt="" className="size-6 shrink-0" />
          <span className="truncate">stillup</span>
        </Link>
        {onClose && (
          <button onClick={onClose} aria-label="Close menu" className="grid size-9 place-items-center rounded-md text-zinc-500 hover:bg-zinc-100">
            <X className="size-5" />
          </button>
        )}
      </div>
      <p className="truncate px-4 pb-3 text-xs text-zinc-500">{workspaceName}</p>
      <div className="border-b border-line" />
      <nav className="flex-1 overflow-y-auto px-3 py-3">
        {items.map(({ to, label, icon: Icon, end }) => (
          <NavLink
            key={to}
            to={to}
            end={end}
            onClick={onNavigate}
            className={({ isActive }) =>
              `flex h-10 items-center gap-3 rounded-md px-2 md:h-9 ${isActive ? 'bg-zinc-200/60 font-medium' : 'hover:bg-zinc-100'}`
            }
          >
            <Icon className="size-4 text-zinc-600" />
            {label}
          </NavLink>
        ))}
      </nav>
      <div className="border-t border-line p-3">
        <p className="truncate px-2 text-xs text-zinc-500">{email}</p>
        <button onClick={onSignOut} className="mt-1 flex h-10 w-full items-center gap-3 rounded-md px-2 text-zinc-700 hover:bg-zinc-100 md:h-9">
          <LogOut className="size-4" /> Sign out
        </button>
      </div>
    </>
  )
}

export default function Shell() {
  const auth = useAuth()
  const navigate = useNavigate()
  const [menuOpen, setMenuOpen] = useState(false)

  useEffect(() => {
    if (!menuOpen) return
    const onKey = (e: KeyboardEvent) => e.key === 'Escape' && setMenuOpen(false)
    window.addEventListener('keydown', onKey)
    return () => window.removeEventListener('keydown', onKey)
  }, [menuOpen])

  if (auth.loading || auth.error) return <Splash />
  if (!auth.installed) return <Navigate to="/setup" replace />
  if (!auth.user) return <Navigate to="/login" replace />
  const { user } = auth
  const workspace = user.workspaces[0]

  async function signOut() {
    try {
      await api('/auth/logout', 'POST')
    } finally {
      // Even if logout failed (expired session, bad CSRF), re-read state so the UI is not stuck.
      await auth.refresh()
      navigate('/login', { replace: true })
    }
  }

  const body = {
    workspaceId: workspace?.id ?? '',
    workspaceName: workspace?.name ?? '',
    email: user.email,
    onSignOut: signOut,
  }

  return (
    <div className="min-h-dvh md:flex">
      {/* Desktop sidebar */}
      <aside className="hidden md:sticky md:top-0 md:flex md:h-dvh md:w-60 md:shrink-0 md:flex-col md:border-r md:border-line md:bg-side">
        <SidebarBody {...body} />
      </aside>

      {/* Mobile drawer */}
      {menuOpen && <div className="fixed inset-0 z-40 bg-black/30 md:hidden" onClick={() => setMenuOpen(false)} />}
      <aside
        className={`fixed inset-y-0 left-0 z-50 flex w-72 max-w-[85vw] flex-col bg-side shadow-xl transition-transform md:hidden ${menuOpen ? 'translate-x-0' : '-translate-x-full'}`}
        inert={!menuOpen}
      >
        <SidebarBody {...body} onNavigate={() => setMenuOpen(false)} onClose={() => setMenuOpen(false)} />
      </aside>

      <div className="flex min-w-0 flex-1 flex-col">
        <header className="sticky top-0 z-10 flex h-14 items-center gap-3 border-b border-line bg-white px-4 md:hidden">
          <button
            onClick={() => setMenuOpen(true)}
            aria-label="Open menu"
            aria-expanded={menuOpen}
            className="grid size-9 place-items-center rounded-md text-zinc-700 hover:bg-zinc-100"
          >
            <Menu className="size-5" />
          </button>
          <Link to="/" className="flex items-center gap-2 font-semibold">
            <img src="/logo.png" alt="" className="size-6" />
            stillup
          </Link>
        </header>

        <main className="mx-auto w-full max-w-5xl flex-1 px-4 py-6 md:px-10 md:py-8">
          <Outlet />
        </main>
      </div>
    </div>
  )
}
