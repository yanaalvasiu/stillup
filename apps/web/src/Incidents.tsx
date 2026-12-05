import { useCallback, useState } from 'react'
import { Link } from 'react-router-dom'
import { api } from './api'
import { ago, usePoll, useWorkspace, type Monitor } from './monitors'
import { EmptyState, ErrorNote, Loading, PageHeader, btn } from './ui'
import { STATUS_DOT, STATUS_LABEL, STATUS_PILL, lasted, usePagedIncidents, type IncidentStatus } from './incident'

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
      <div role="group" aria-label="Filter by status" className="mt-4 inline-flex max-w-full overflow-x-auto rounded-xl border border-line bg-white p-0.5">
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
        <div className="mt-6 overflow-x-auto rounded-2xl border border-line bg-white shadow-card">
          <table className="w-full min-w-[640px] text-left text-sm">
            <thead className="border-b border-line text-neutral-500">
              <tr>
                <th scope="col" className="px-4 py-3 font-medium">Incident</th>
                <th scope="col" className="px-4 py-3 font-medium">Status</th>
                <th scope="col" className="px-4 py-3 font-medium">Severity</th>
                <th scope="col" className="px-4 py-3 font-medium">Duration</th>
                <th scope="col" className="px-4 py-3 font-medium">Started</th>
              </tr>
            </thead>
            <tbody className="divide-y divide-line">
              {items.map((i) => (
                <tr key={i.id} className="hover:bg-neutral-50">
                  <td className="px-4 py-3">
                    <Link to={`/incidents/${i.id}`} className="block">
                      <span className="font-medium text-neutral-900">{names[i.monitor_id] ?? 'Unknown monitor'}</span>
                      <span className="block text-neutral-500 capitalize">{i.condition}</span>
                    </Link>
                  </td>
                  <td className="px-4 py-3">
                    <span className={`inline-flex items-center gap-1.5 rounded-full px-2.5 py-0.5 text-xs font-medium ${STATUS_PILL[i.status]}`}>
                      <span aria-hidden="true" className={`size-1.5 rounded-full ${STATUS_DOT[i.status]}`} />
                      {STATUS_LABEL[i.status]}
                    </span>
                  </td>
                  <td className="px-4 py-3 capitalize text-neutral-700">{i.severity}</td>
                  <td className="px-4 py-3 tabular-nums text-neutral-700">{i.resolved_at ? lasted(i.started_at, i.resolved_at) : `Ongoing ${lasted(i.started_at, null)}`}</td>
                  <td className="px-4 py-3 tabular-nums text-neutral-500">{ago(i.started_at)}</td>
                </tr>
              ))}
            </tbody>
          </table>
        </div>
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
