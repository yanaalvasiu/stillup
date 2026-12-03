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
