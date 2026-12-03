import { useCallback, useState } from 'react'
import { Link } from 'react-router-dom'
import { api } from './api'
import { ago, usePoll, useWorkspace, type Monitor } from './monitors'
import { STATUS_DOT, STATUS_LABEL, usePagedIncidents, type IncidentStatus } from './incident'

const FILTERS: { value: IncidentStatus | ''; label: string }[] = [
  { value: '', label: 'All' },
  { value: 'open', label: 'Open' },
  { value: 'acknowledged', label: 'Acknowledged' },
  { value: 'resolved', label: 'Resolved' },
]

export default function Incidents() {
  const { ws } = useWorkspace()
  const wsId = ws?.id
  const [filter, setFilter] = useState<IncidentStatus | ''>('')
  const [cursor, setCursor] = useState<string | null>(null)
  const [names, setNames] = useState<Record<string, string>>({})
  const [namesError, setNamesError] = useState('')
  const { items, meta, error: loadError, load: loadIncidents } = usePagedIncidents(wsId, filter, undefined, cursor)

  const load = useCallback(async () => {
    await loadIncidents()
    if (!wsId) return
    try {
      const monitors = (await api<Monitor[]>(`/workspaces/${wsId}/monitors`)) ?? []
      setNames(Object.fromEntries(monitors.map((m) => [m.id, m.name])))
      setNamesError('')
    } catch {
      setNamesError('Could not load monitor names.')
    }
  }, [wsId, loadIncidents])
  usePoll(load)

  return (
    <>
      <h1 className="text-xl font-semibold tracking-tight">Incidents</h1>
      <div role="group" aria-label="Filter by status" className="mt-4 flex flex-wrap gap-2">
        {FILTERS.map((f) => (
          <button
            key={f.label}
            aria-pressed={filter === f.value}
            onClick={() => {
              setFilter(f.value)
              setCursor(null)
            }}
            className={`rounded-lg px-3 py-1.5 text-sm font-medium ${filter === f.value ? 'bg-neutral-900 text-white' : 'border border-neutral-300 hover:bg-neutral-50'}`}
          >
            {f.label}
          </button>
        ))}
      </div>
      {(loadError || namesError) && <p role="alert" className="mt-3 text-sm text-red-700">{loadError || namesError}</p>}
      {!items && !loadError && <p role="status" className="mt-6 text-sm text-neutral-500">Loading…</p>}

      {items?.length === 0 && cursor === null && (
        <div className="mt-6 rounded-xl border border-dashed border-neutral-300 px-6 py-14 text-center">
          <h2 className="font-medium">No incidents</h2>
          <p className="mx-auto mt-1 max-w-sm text-sm text-neutral-500">Incidents open when a monitor goes down and close when it recovers.</p>
        </div>
      )}

      {items && items.length > 0 && (
        <ul className="mt-6 divide-y divide-neutral-100 border-y border-neutral-100">
          {items.map((i) => (
            <li key={i.id}>
              <Link to={`/incidents/${i.id}`} className="flex flex-wrap items-center gap-x-4 gap-y-1 py-3 hover:bg-neutral-50">
                <span className="min-w-0 flex-1 basis-56">
                  <span className="block truncate font-medium">{names[i.monitor_id] ?? 'Unknown monitor'}</span>
                  <span className="block text-sm capitalize text-neutral-500">{i.condition}</span>
                </span>
                <span className="inline-flex w-36 items-center gap-1.5 text-sm">
                  <span aria-hidden="true" className={`size-2 rounded-full ${STATUS_DOT[i.status]}`} />
                  {STATUS_LABEL[i.status]}
                </span>
                <span className="w-32 text-sm text-neutral-500">Started {ago(i.started_at)}</span>
              </Link>
            </li>
          ))}
        </ul>
      )}

      {items && (meta?.prev_cursor || meta?.next_cursor) && (
        <div className="mt-4 flex justify-between text-sm">
          <button disabled={!meta.prev_cursor} onClick={() => setCursor(meta.prev_cursor)} className="rounded-lg border border-neutral-300 px-3 py-1.5 font-medium hover:bg-neutral-50 disabled:opacity-40">Newer</button>
          <button disabled={!meta.next_cursor} onClick={() => setCursor(meta.next_cursor)} className="rounded-lg border border-neutral-300 px-3 py-1.5 font-medium hover:bg-neutral-50 disabled:opacity-40">Older</button>
        </div>
      )}
    </>
  )
}
