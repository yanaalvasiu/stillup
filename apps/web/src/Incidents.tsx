import { useCallback, useState } from 'react'
import { Link } from 'react-router-dom'
import { api } from './api'
import { ago, usePoll, useWorkspace, type Monitor } from './monitors'
import { EmptyState, ErrorNote, Loading, PageHeader, btn } from './ui'
import { STATUS_LABEL, STATUS_PILL, lasted, usePagedIncidents, type IncidentStatus } from './incident'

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
      <PageHeader title="Incidents" />
      <div role="group" aria-label="Filter by status" className="mt-4 inline-flex max-w-full overflow-x-auto rounded-lg border border-line p-0.5">
        {FILTERS.map((f) => (
          <button
            key={f.label}
            aria-pressed={filter === f.value}
            onClick={() => {
              setFilter(f.value)
              setCursor(null)
            }}
            className={`shrink-0 rounded-md px-3 py-1.5 text-sm font-medium ${filter === f.value ? 'bg-neutral-900 text-white' : 'text-neutral-600 hover:text-neutral-900'}`}
          >
            {f.label}
          </button>
        ))}
      </div>
      {(loadError || namesError) && <div className="mt-3"><ErrorNote onRetry={() => void load()}>{loadError || namesError}</ErrorNote></div>}
      {!items && !loadError && <div className="mt-6"><Loading /></div>}

      {items?.length === 0 && cursor === null && (
        <div className="mt-6">
          <EmptyState title={filter ? `No ${STATUS_LABEL[filter].toLowerCase()} incidents` : 'No incidents'}>
            Incidents open when a monitor goes down and close when it recovers.
          </EmptyState>
        </div>
      )}

      {items && items.length > 0 && (
        <ul className="mt-6 divide-y divide-line rounded-xl border border-line">
          {items.map((i) => (
            <li key={i.id}>
              <Link to={`/incidents/${i.id}`} className="flex flex-wrap items-center gap-x-4 gap-y-1 px-4 py-3 hover:bg-neutral-50">
                <span className={`w-28 rounded-full border px-2.5 py-0.5 text-center text-xs font-medium ${STATUS_PILL[i.status]}`}>{STATUS_LABEL[i.status]}</span>
                <span className="min-w-0 flex-1 basis-48">
                  <span className="block truncate font-medium">{names[i.monitor_id] ?? 'Unknown monitor'}</span>
                  <span className="block text-sm text-neutral-500"><span className="capitalize">{i.condition}</span> · {i.severity}</span>
                </span>
                <span className="w-48 text-sm text-neutral-500">
                  {i.resolved_at ? `Lasted ${lasted(i.started_at, i.resolved_at)} · ${ago(i.resolved_at)}` : `Ongoing ${lasted(i.started_at, null)} · since ${ago(i.started_at)}`}
                </span>
              </Link>
            </li>
          ))}
        </ul>
      )}

      {items && (meta?.prev_cursor || meta?.next_cursor) && (
        <div className="mt-4 flex justify-between text-sm">
          <button disabled={!meta.prev_cursor} onClick={() => setCursor(meta.prev_cursor)} className={btn}>Newer</button>
          <button disabled={!meta.next_cursor} onClick={() => setCursor(meta.next_cursor)} className={btn}>Older</button>
        </div>
      )}
    </>
  )
}
