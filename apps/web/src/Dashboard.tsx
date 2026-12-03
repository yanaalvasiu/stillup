import { useCallback, useState } from 'react'
import { Link } from 'react-router-dom'
import { api } from './api'
import StateBadge from './StateBadge'
import { ago, describe, usePoll, useWorkspace, type Monitor } from './monitors'
import { STATUS_DOT, STATUS_LABEL, usePagedIncidents } from './incident'

export const addLink = 'rounded-lg bg-neutral-900 px-4 py-2 text-sm font-medium text-white hover:bg-neutral-700'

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

  // Active = open or acknowledged. The API filters one status per request, so fetch both and merge.
  const { items: openItems, load: loadOpen } = usePagedIncidents(wsId, 'open')
  const { items: ackedItems, load: loadAcked } = usePagedIncidents(wsId, 'acknowledged')
  const loadActive = useCallback(async () => {
    await Promise.all([loadOpen(), loadAcked()])
  }, [loadOpen, loadAcked])
  usePoll(loadActive)
  const active = [...(openItems ?? []), ...(ackedItems ?? [])]
    .sort((a, b) => b.started_at.localeCompare(a.started_at))
    .slice(0, 5)

  return (
    <>
      <div className="flex items-center gap-3">
        <h1 className="text-xl font-semibold tracking-tight">Monitors</h1>
        {canEdit && monitors && monitors.length > 0 && <Link to="/monitors/new" className={`${addLink} ml-auto`}>Add monitor</Link>}
      </div>
      {error && <p role="alert" className="mt-3 text-sm text-red-700">{error}</p>}

      {active.length > 0 && (
        <section className="mt-6">
          <div className="flex items-center gap-3">
            <h2 className="text-sm font-medium text-neutral-500">Active incidents</h2>
            <Link to="/incidents" className="ml-auto text-sm text-neutral-500 hover:text-neutral-900">All incidents</Link>
          </div>
          <ul className="mt-2 divide-y divide-neutral-100 border-y border-neutral-100">
            {active.map((i) => (
              <li key={i.id}>
                <Link to={`/incidents/${i.id}`} className="flex items-center gap-4 py-2 text-sm hover:bg-neutral-50">
                  <span className="inline-flex w-36 items-center gap-1.5">
                    <span aria-hidden="true" className={`size-2 rounded-full ${STATUS_DOT[i.status]}`} />
                    {STATUS_LABEL[i.status]}
                  </span>
                  <span className="capitalize text-neutral-500">{i.condition}</span>
                  <span className="ml-auto text-neutral-500">Started {ago(i.started_at)}</span>
                </Link>
              </li>
            ))}
          </ul>
        </section>
      )}

      {monitors?.length === 0 && (
        <div className="mt-6 rounded-xl border border-dashed border-neutral-300 px-6 py-14 text-center">
          <h2 className="font-medium">No monitors yet</h2>
          <p className="mx-auto mt-1 max-w-sm text-sm text-neutral-500">
            {canEdit ? 'Add a URL and stillup checks it for you, then opens an incident if it goes down.' : 'Ask an owner, admin or editor to add one.'}
          </p>
          {canEdit && <Link to="/monitors/new" className={`${addLink} mt-5 inline-block`}>Add monitor</Link>}
        </div>
      )}

      {monitors && monitors.length > 0 && (
        <ul className="mt-6 divide-y divide-neutral-100 border-y border-neutral-100">
          {monitors.map((m) => (
            <li key={m.id}>
              <Link to={`/monitors/${m.id}`} className="flex flex-wrap items-center gap-x-4 gap-y-1 py-3 hover:bg-neutral-50">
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
      )}
    </>
  )
}
