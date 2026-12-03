import { useCallback, useState } from 'react'
import { Link, useParams } from 'react-router-dom'
import { api, ApiError } from './api'
import { ago, usePoll, useWorkspace, type Monitor } from './monitors'
import StateBadge from './StateBadge'
import { STATUS_DOT, STATUS_LABEL, TRANSITION_LABEL, actorName, resolveNeedsConfirm, type IncidentDetail as Detail } from './incident'

export default function IncidentDetail() {
  const { id } = useParams()
  const { ws, canEdit } = useWorkspace()
  const wsId = ws?.id
  const [incident, setIncident] = useState<Detail | null>(null)
  const [monitor, setMonitor] = useState<Monitor | null>(null)
  const [loadError, setLoadError] = useState('')
  const [actionError, setActionError] = useState('')
  const [comment, setComment] = useState('')
  const [busy, setBusy] = useState(false)

  const load = useCallback(async () => {
    if (!wsId || !id) return
    try {
      const i = await api<Detail>(`/workspaces/${wsId}/incidents/${id}`)
      if (!i) return
      setIncident(i)
      setMonitor(await api<Monitor>(`/workspaces/${wsId}/monitors/${i.monitor_id}`))
      setLoadError('')
    } catch (e) {
      setLoadError(e instanceof ApiError && e.status === 404 ? 'Incident not found.' : 'Could not load this incident.')
    }
  }, [wsId, id])
  usePoll(load)

  async function act(to: 'acknowledge' | 'resolve') {
    if (to === 'resolve' && resolveNeedsConfirm(monitor?.state) && !confirm(`${monitor.name} is still down. Resolving closes this incident only; the monitor stays down and its recorded downtime is kept. Continue?`)) return
    setBusy(true)
    setActionError('')
    try {
      await api(`/workspaces/${wsId}/incidents/${id}/${to}`, 'POST', { comment: comment.trim() || null })
      setComment('')
    } catch (e) {
      // A 409 means someone else changed the incident first; the reload below shows the current state.
      setActionError(e instanceof ApiError ? e.message : 'Could not reach the server.')
    } finally {
      await load()
      setBusy(false)
    }
  }

  if (loadError && !incident) return <p role="alert" className="text-sm text-red-700">{loadError}</p>
  if (!incident) return <p role="status" className="text-sm text-neutral-500">Loading…</p>

  return (
    <>
      <Link to="/incidents" className="text-sm text-neutral-500 hover:text-neutral-900">← Incidents</Link>
      <div className="mt-3 flex flex-wrap items-center gap-x-4 gap-y-2">
        <h1 className="text-xl font-semibold tracking-tight">
          <Link to={`/monitors/${incident.monitor_id}`} className="hover:underline">{monitor?.name ?? 'Unknown monitor'}</Link>
        </h1>
        {monitor && <StateBadge state={monitor.state} lastOutcome={monitor.last_check?.outcome} />}
      </div>
      <p className="mt-1 flex items-center gap-1.5 text-sm text-neutral-600">
        <span aria-hidden="true" className={`size-2 rounded-full ${STATUS_DOT[incident.status]}`} />
        Incident {STATUS_LABEL[incident.status].toLowerCase()} · <span className="capitalize">{incident.condition}</span> · {incident.severity} · started {ago(incident.started_at)}
      </p>
      {loadError && <p role="alert" className="mt-3 text-sm text-red-700">{loadError}</p>}

      {canEdit && incident.status !== 'resolved' && (
        <section className="mt-6 rounded-xl border border-neutral-200 p-4">
          <label className="block text-sm font-medium" htmlFor="incident-comment">Comment (optional)</label>
          <textarea
            id="incident-comment"
            value={comment}
            onChange={(e) => setComment(e.target.value)}
            maxLength={1000}
            rows={2}
            className="mt-1 block w-full rounded-lg border border-neutral-300 px-3 py-2 text-sm"
          />
          <div className="mt-3 flex flex-wrap gap-2">
            {incident.status === 'open' && (
              <button disabled={busy} onClick={() => void act('acknowledge')} className="rounded-lg border border-neutral-300 px-4 py-2 text-sm font-medium hover:bg-neutral-50 disabled:opacity-50">Acknowledge</button>
            )}
            <button disabled={busy} onClick={() => void act('resolve')} className="rounded-lg bg-neutral-900 px-4 py-2 text-sm font-medium text-white hover:bg-neutral-700 disabled:opacity-50">Resolve</button>
          </div>
          {actionError && <p role="alert" className="mt-3 text-sm text-red-700">{actionError}</p>}
        </section>
      )}

      <h2 className="mt-8 text-sm font-medium text-neutral-500">Timeline</h2>
      <ol className="mt-3 space-y-4 border-l border-neutral-200 pl-5">
        {incident.events.map((e, n) => (
          <li key={n} className="relative">
            <span aria-hidden="true" className="absolute -left-[25px] top-1.5 size-2 rounded-full bg-neutral-400" />
            <p className="text-sm font-medium">{TRANSITION_LABEL[e.transition]} <span className="font-normal text-neutral-500">by {actorName(e)}</span></p>
            <p className="text-xs text-neutral-500">{new Date(e.occurred_at).toLocaleString()}</p>
            {e.comment && <p className="mt-1 whitespace-pre-line text-sm text-neutral-700">{e.comment}</p>}
          </li>
        ))}
      </ol>
    </>
  )
}
