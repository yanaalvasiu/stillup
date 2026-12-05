import { useEffect, useState } from 'react'
import { Link, Navigate, NavLink, Outlet, useLocation, useNavigate } from 'react-router-dom'
import { AlertTriangle, Bell, ExternalLink, Globe, LayoutDashboard, LogOut, Menu, Users, X, type LucideIcon } from 'lucide-react'
import { api } from './api'
import { useAuth } from './auth'
import { usePoll } from './monitors'
import { usePagedIncidents } from './incident'
import { Splash } from './ui'

type Item = { to: string; label: string; icon: LucideIcon; end?: boolean; external?: boolean; badge?: number }

const TITLES: [string, string][] = [['/incidents', 'Incidents'], ['/alerts', 'Alert channels'], ['/team', 'Team'], ['/monitors/new', 'Add monitor'], ['/monitors', 'Monitor']]

function SidebarBody({ workspaceId, workspaceName, email, openIncidents, onNavigate, onClose, onSignOut }: {
  workspaceId: string
  workspaceName: string
  email: string
  openIncidents: number
  onNavigate?: () => void
  onClose?: () => void
  onSignOut: () => void
}) {
  const items: Item[] = [
    { to: '/', label: 'Overview', icon: LayoutDashboard, end: true },
    { to: '/incidents', label: 'Incidents', icon: AlertTriangle, badge: openIncidents },
    { to: '/alerts', label: 'Alert channels', icon: Bell },
    { to: '/team', label: 'Team', icon: Users },
    { to: `/status/${workspaceId}`, label: 'Status page', icon: Globe, external: true },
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
        {items.map(({ to, label, icon: Icon, end, external, badge }) =>
          external ? (
            <a key={to} href={to} target="_blank" rel="noreferrer" className="flex h-10 items-center gap-3 rounded-xl px-2.5 hover:bg-zinc-100 md:h-9">
              <Icon className="size-4 text-zinc-600" />
              {label}
              <ExternalLink className="ml-auto size-3.5 text-zinc-400" aria-label="opens in a new tab" />
            </a>
          ) : (
            <NavLink
              key={to}
              to={to}
              end={end}
              onClick={onNavigate}
              className={({ isActive }) =>
                `flex h-10 items-center gap-3 rounded-xl px-2.5 md:h-9 ${isActive ? 'bg-emerald-50 font-medium text-emerald-700 [&_svg]:text-emerald-600' : 'text-neutral-700 hover:bg-zinc-100'}`
              }
            >
              <Icon className="size-4 text-zinc-600" />
              {label}
              {!!badge && <span className="ml-auto rounded-full bg-bad px-1.5 text-xs font-medium tabular-nums text-white" aria-label={`${badge} open`}>{badge}</span>}
            </NavLink>
          ),
        )}
      </nav>
      <div className="border-t border-line p-3">
        <p className="truncate px-2 text-xs text-zinc-500">{email}</p>
        <button onClick={onSignOut} className="mt-1 flex h-10 w-full items-center gap-3 rounded-xl px-2.5 text-zinc-700 hover:bg-zinc-100 md:h-9">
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
  const { pathname } = useLocation()
  const wsId = auth.loading || auth.error ? undefined : auth.user?.workspaces[0]?.id
  const open = usePagedIncidents(wsId, 'open')
  usePoll(open.load)
  const openCount = open.items?.length ?? 0
  const title = pathname === '/' ? 'Overview' : (TITLES.find(([p]) => pathname.startsWith(p))?.[1] ?? 'stillup')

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
    openIncidents: openCount,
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
        <header className="sticky top-0 z-10 flex h-14 items-center gap-3 border-b border-line bg-white/90 px-4 backdrop-blur md:hidden">
          <button
            onClick={() => setMenuOpen(true)}
            aria-label="Open menu"
            aria-expanded={menuOpen}
            className="grid size-9 place-items-center rounded-md text-zinc-700 hover:bg-zinc-100"
          >
            <Menu className="size-5" />
          </button>
          <Link to="/" aria-label="stillup home"><img src="/logo.png" alt="" className="size-6" /></Link>
          <span className="truncate font-semibold">{title}</span>
          {openCount > 0 && <Link to="/incidents" className="ml-auto rounded-full bg-bad px-2 py-0.5 text-xs font-medium text-white">{openCount} open</Link>}
        </header>

        <header className="sticky top-0 z-10 hidden h-16 items-center gap-3 border-b border-line bg-white/90 px-10 backdrop-blur md:flex">
          <span className="truncate text-sm font-medium text-neutral-700">{workspace?.name ?? 'stillup'}</span>
          <div className="ml-auto flex items-center gap-2">
            <Link to="/incidents" aria-label={openCount > 0 ? `${openCount} open incidents` : 'Incidents'} className="relative grid size-9 place-items-center rounded-full text-neutral-600 hover:bg-zinc-100">
              <Bell className="size-5" />
              {openCount > 0 && <span aria-hidden="true" className="absolute right-2 top-2 size-2 rounded-full bg-bad ring-2 ring-white" />}
            </Link>
            <button onClick={() => void signOut()} title="Sign out" aria-label="Sign out" className="grid size-9 place-items-center rounded-full bg-emerald-100 text-sm font-semibold text-emerald-800 hover:bg-emerald-200">
              {user.email.charAt(0).toUpperCase()}
            </button>
          </div>
        </header>

        <main className="mx-auto w-full max-w-5xl flex-1 px-4 py-6 md:px-10 md:py-8">
          <Outlet />
        </main>
      </div>
    </div>
  )
}
