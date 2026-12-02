import { useCallback, useState } from 'react'
import { Link } from 'react-router-dom'
import { api } from './api'
import StateBadge from './StateBadge'
import { ago, describe, usePoll, useWorkspace, type Monitor } from './monitors'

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

  return (
    <>
      <div className="flex items-center gap-3">
        <h1 className="text-xl font-semibold tracking-tight">Monitors</h1>
        {canEdit && monitors && monitors.length > 0 && <Link to="/monitors/new" className={`${addLink} ml-auto`}>Add monitor</Link>}
      </div>
      {error && <p role="alert" className="mt-3 text-sm text-red-700">{error}</p>}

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
