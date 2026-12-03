import { useCallback, useState } from 'react'
import { Link } from 'react-router-dom'
import { api } from './api'
import StateBadge from './StateBadge'
import { ago, describe, usePoll, useWorkspace, type Monitor, type State } from './monitors'
import { STATUS_DOT, STATUS_LABEL, usePagedIncidents } from './incident'

export const addLink = 'rounded-lg bg-neutral-900 px-4 py-2 text-sm font-medium text-white hover:bg-neutral-700'

type Group = 'down' | 'attention' | 'up' | 'idle' | 'paused'

// Every State maps to exactly one group, so the type checker flags a state that would otherwise vanish.
const GROUP: Record<State, Group> = {
  down: 'down',
  suspect: 'attention',
  recovering: 'attention',
  degraded: 'attention',
  up: 'up',
  pending: 'idle',
  unknown: 'idle',
  paused: 'paused',
}

const GROUPS: { key: Group; label: string }[] = [
  { key: 'down', label: 'Down' },
  { key: 'attention', label: 'Needs attention' },
  { key: 'up', label: 'Up' },
  { key: 'idle', label: 'No data yet' },
  { key: 'paused', label: 'Paused' },
]

function Stat({ label, value, tone }: { label: string; value: string; tone?: string }) {
  return (
    <div className="rounded-xl border border-line p-4 shadow-[0_1px_2px_rgba(0,0,0,0.03)]">
      <p className="text-xs font-medium text-neutral-500">{label}</p>
      <p className={`mt-1 text-xl font-semibold tracking-tight tabular-nums ${tone ?? ''}`}>{value}</p>
    </div>
  )
}

export default function Dashboard() {
  const { ws, canEdit } = useWorkspace()
  const wsId = ws?.id
  const [monitors, setMonitors] = useState<Monitor[] | null>(null)
  const [error, setError] = useState('')

  const load = useCallback(async () => {
    if (!wsId) return
    try {
      setMonitors((await api<Monitor[]>(`/workspaces/${wsId}/monitors`)) ?? [])
      setError('')
    } catch {
      setError('Could not load monitors.')
    }
  }, [wsId])
  usePoll(load)

  // Active = open or acknowledged. The API takes one status per request, so fetch both and merge.
  const open = usePagedIncidents(wsId, 'open')
  const acked = usePagedIncidents(wsId, 'acknowledged')
  const { load: loadOpen } = open
  const { load: loadAcked } = acked
  const loadActive = useCallback(async () => {
    await Promise.all([loadOpen(), loadAcked()])
  }, [loadOpen, loadAcked])
  usePoll(loadActive)
  const activeAll = [...(open.items ?? []), ...(acked.items ?? [])].sort((a, b) => b.started_at.localeCompare(a.started_at))
  // A full page on either request means there may be more, so the count shows "N+".
  const activeMore = !!open.meta?.next_cursor || !!acked.meta?.next_cursor
  const incidentError = open.error || acked.error

  const count = (g: Group) => (monitors ?? []).filter((m) => GROUP[m.state] === g).length
  const grouped = GROUPS.map((g) => ({ ...g, items: (monitors ?? []).filter((m) => GROUP[m.state] === g.key) })).filter((g) => g.items.length > 0)

  return (
    <div className="space-y-8">
      <div className="flex items-center gap-3">
        <h1 className="text-lg font-semibold tracking-tight">Overview</h1>
        {canEdit && monitors && monitors.length > 0 && <Link to="/monitors/new" className={`${addLink} ml-auto`}>Add monitor</Link>}
      </div>
      {error && <p role="alert" className="text-sm text-red-700">{error}</p>}

      {monitors && monitors.length > 0 && (
        <section className="grid grid-cols-2 gap-3 md:grid-cols-4">
          <Stat label="Monitors" value={String(monitors.length)} />
          <Stat label="Down" value={String(count('down'))} tone={count('down') ? 'text-red-600' : ''} />
          <Stat label="Needs attention" value={String(count('attention'))} tone={count('attention') ? 'text-amber-600' : ''} />
          <Stat label="Active incidents" value={`${activeAll.length}${activeMore ? '+' : ''}`} tone={activeAll.length ? 'text-red-600' : ''} />
        </section>
      )}

      {monitors?.length === 0 && (
        <div className="rounded-xl border border-dashed border-neutral-300 px-6 py-14 text-center">
          <h2 className="font-medium">No monitors yet</h2>
          <p className="mx-auto mt-1 max-w-sm text-sm text-neutral-500">
            {canEdit ? 'Add a URL and stillup checks it for you, then opens an incident if it goes down.' : 'Ask an owner, admin or editor to add one.'}
          </p>
          {canEdit && <Link to="/monitors/new" className={`${addLink} mt-5 inline-block`}>Add monitor</Link>}
        </div>
      )}

      {(activeAll.length > 0 || incidentError) && (
        <section>
          <div className="flex items-center gap-3">
            <h2 className="text-sm font-medium text-neutral-500">Active incidents</h2>
            <Link to="/incidents" className="ml-auto text-sm text-neutral-500 hover:text-neutral-900">All incidents</Link>
          </div>
          {incidentError && <p role="alert" className="mt-2 text-sm text-red-700">{incidentError}</p>}
          <ul className="mt-2 divide-y divide-line rounded-xl border border-line">
            {activeAll.slice(0, 5).map((i) => (
              <li key={i.id}>
                <Link to={`/incidents/${i.id}`} className="flex flex-wrap items-center gap-x-4 gap-y-1 px-4 py-2.5 text-sm hover:bg-neutral-50">
                  <span className="min-w-0 flex-1 basis-40 truncate font-medium">{monitors?.find((m) => m.id === i.monitor_id)?.name ?? 'Unknown monitor'}</span>
                  <span className="inline-flex items-center gap-1.5">
                    <span aria-hidden="true" className={`size-2 rounded-full ${STATUS_DOT[i.status]}`} />
                    {STATUS_LABEL[i.status]}
                  </span>
                  <span className="capitalize text-neutral-500">{i.condition}</span>
                  <span className="text-neutral-500">Started {ago(i.started_at)}</span>
                </Link>
              </li>
            ))}
          </ul>
        </section>
      )}

      {grouped.map((g) => (
        <section key={g.key}>
          <h2 className="text-sm font-medium text-neutral-500">
            {g.label} <span className="tabular-nums">· {count(g.key)}</span>
          </h2>
          <ul className="mt-2 divide-y divide-line rounded-xl border border-line">
            {g.items.map((m) => (
              <li key={m.id}>
                <Link to={`/monitors/${m.id}`} className="flex flex-wrap items-center gap-x-4 gap-y-1 px-4 py-3 hover:bg-neutral-50">
                  <span className="min-w-0 flex-1 basis-56">
                    <span className="block truncate font-medium">{m.name}</span>
                    <span className="block truncate text-sm text-neutral-500">{m.url}</span>
                  </span>
                  <span className="w-44"><StateBadge state={m.state} lastOutcome={m.last_check?.outcome} /></span>
                  <span className="w-56 text-sm text-neutral-500">
                    {m.last_check ? (
                      <>
                        {describe(m.last_check)}
                        {m.last_check.outcome !== 'unknown' && <span className="tabular-nums"> · {m.last_check.total_ms} ms</span>}
                        <span> · {ago(m.last_check.observed_at)}</span>
                      </>
                    ) : (
                      'No checks yet'
                    )}
                  </span>
                </Link>
              </li>
            ))}
          </ul>
        </section>
      ))}
    </div>
  )
}
