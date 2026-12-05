import { useEffect, useState } from 'react'
import { api } from './api'
import { useAuth } from './auth'

export type State = 'pending' | 'up' | 'suspect' | 'down' | 'recovering' | 'paused' | 'unknown' | 'degraded'
export type LastCheck = { outcome: 'up' | 'down' | 'unknown'; error_class: string | null; status_code: number | null; total_ms: number; observed_at: string }
export type Monitor = {
  id: string
  name: string
  url: string
  method: 'GET' | 'HEAD'
  interval_seconds: number
  timeout_ms: number
  status_min: number
  status_max: number
  enabled: boolean
  published: boolean
  show_latency: boolean
  state: State
  last_check: LastCheck | null
  availability_24h?: Availability
}
export type Availability = {
  window_seconds: number
  known_seconds: number
  downtime_seconds: number
  unknown_seconds: number
  coverage_pct: number | null
  uptime_pct: number | null
}
export type Check = LastCheck & { id: string; dns_ms: number; connect_ms: number; tls_ms: number; ttfb_ms: number }

/** First workspace plus whether this role may change monitors (the API enforces it too). */
export function useWorkspace() {
  const auth = useAuth()
  const ws = !auth.loading && !auth.error ? auth.user?.workspaces[0] : undefined
  return { ws, canEdit: !!ws && ['owner', 'admin', 'editor'].includes(ws.role) }
}

/** Runs `load` now and every `ms` while the tab is visible; stops on unmount. `load` must be memoized. */
export function usePoll(load: () => Promise<void>, ms = 20000) {
  useEffect(() => {
    void load()
    const id = setInterval(() => {
      if (!document.hidden) void load()
    }, ms)
    return () => clearInterval(id)
  }, [load, ms])
}

const REASON: Record<string, string> = {
  blocked: 'Blocked: private or internal address',
  invalid: 'Invalid URL or method',
  dns: 'DNS lookup failed',
  connect: 'Could not connect',
  tls: 'TLS error',
  timeout: 'Timed out',
  redirect: 'Too many redirects',
}

/** One readable line for a check; says why when a check could not run or failed. */
export function describe(c: Pick<LastCheck, 'outcome' | 'error_class' | 'status_code'>) {
  if (c.error_class === 'status') return `HTTP ${c.status_code}`
  if (c.error_class) return REASON[c.error_class] ?? c.error_class
  return c.outcome === 'up' ? `HTTP ${c.status_code}` : 'No result'
}

export function ago(iso: string) {
  const s = Math.max(0, Math.round((Date.now() - new Date(iso).getTime()) / 1000))
  if (s < 60) return `${s}s ago`
  if (s < 3600) return `${Math.round(s / 60)}m ago`
  return s < 86400 ? `${Math.round(s / 3600)}h ago` : `${Math.round(s / 86400)}d ago`
}

/** Number of alert channels, or null while unknown. Only owners and admins may read them, so others always get null. */
export function useChannelCount() {
  const { ws } = useWorkspace()
  const [n, setN] = useState<number | null>(null)
  const id = ws?.id
  const manage = ws?.role === 'owner' || ws?.role === 'admin'
  useEffect(() => {
    if (!id || !manage) return
    api<unknown[]>(`/workspaces/${id}/alert-channels`).then((c) => setN(c?.length ?? 0)).catch(() => setN(null))
  }, [id, manage])
  return n
}
