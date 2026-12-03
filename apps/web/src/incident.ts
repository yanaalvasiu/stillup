import { useCallback, useState } from 'react'
import { apiPage } from './api'

export type IncidentStatus = 'open' | 'acknowledged' | 'resolved'
export type Incident = {
  id: string
  monitor_id: string
  condition: string
  status: IncidentStatus
  severity: string
  started_at: string
  acknowledged_at: string | null
  acknowledged_by: string | null
  resolved_at: string | null
}
export type IncidentEvent = {
  transition: 'opened' | 'acknowledged' | 'resolved'
  comment: string | null
  occurred_at: string
  actor: { id: string; name: string } | null
}
export type IncidentDetail = Incident & { events: IncidentEvent[] }

export const STATUS_LABEL: Record<IncidentStatus, string> = {
  open: 'Open',
  acknowledged: 'Acknowledged',
  resolved: 'Resolved',
}

export const STATUS_DOT: Record<IncidentStatus, string> = {
  open: 'bg-bad',
  acknowledged: 'bg-warn',
  resolved: 'bg-ok',
}

export const TRANSITION_LABEL: Record<IncidentEvent['transition'], string> = {
  opened: 'Opened',
  acknowledged: 'Acknowledged',
  resolved: 'Resolved',
}

/** Resolving a monitor that is still down needs confirmation: only the incident closes, the monitor stays down. */
export function resolveNeedsConfirm(state: string | undefined) {
  return state === 'down'
}

/** Who made a transition; automatic ones have no actor. */
export function actorName(e: Pick<IncidentEvent, 'actor'>) {
  return e.actor ? e.actor.name : 'Automatic'
}

type Page = { data: Incident[]; meta: { next_cursor: string | null; prev_cursor: string | null } }

/**
 * One page (50) of incidents, newest first, for `status` (all when empty), optionally one monitor, from `cursor`.
 * `items` is null until the page for the current query has loaded, so a filter change never shows old rows.
 */
export function usePagedIncidents(wsId: string | undefined, status: IncidentStatus | '', monitorId?: string, cursor: string | null = null) {
  const [page, setPage] = useState<{ key: string; page: Page } | null>(null)
  const [error, setError] = useState('')
  const key = `${status}|${monitorId ?? ''}|${cursor ?? ''}`

  const load = useCallback(async () => {
    if (!wsId) return
    const q = new URLSearchParams({ limit: '50' })
    if (status) q.set('status', status)
    if (monitorId) q.set('monitor_id', monitorId)
    if (cursor) q.set('cursor', cursor)
    try {
      setPage({ key, page: await apiPage<Incident>(`/workspaces/${wsId}/incidents?${q}`) })
      setError('')
    } catch {
      setError('Could not load incidents.')
    }
  }, [wsId, status, monitorId, cursor, key])

  const current = page?.key === key ? page.page : null
  return { items: current?.data ?? null, meta: current?.meta ?? null, error, load }
}

export const STATUS_PILL: Record<IncidentStatus, string> = {
  open: 'bg-red-50 text-red-700 border-red-200',
  acknowledged: 'bg-amber-50 text-amber-800 border-amber-200',
  resolved: 'bg-emerald-50 text-emerald-700 border-emerald-200',
}

/** Plain-language next step for each status. */
export const STATUS_HINT: Record<IncidentStatus, string> = {
  open: 'Nobody has picked this up yet. Acknowledge it to tell your team you are on it.',
  acknowledged: 'Someone is working on it. Resolve it once the monitor is healthy again.',
  resolved: 'This incident is closed.',
}

/** "12m", "3h 5m", "2d 4h" between two ISO times (now when `end` is null). */
export function lasted(start: string, end: string | null) {
  const s = Math.max(0, Math.round(((end ? Date.parse(end) : Date.now()) - Date.parse(start)) / 1000))
  if (s < 60) return `${s}s`
  const m = Math.floor(s / 60)
  if (m < 60) return `${m}m`
  const h = Math.floor(m / 60)
  if (h < 24) return `${h}h ${m % 60}m`
  return `${Math.floor(h / 24)}d ${h % 24}h`
}
