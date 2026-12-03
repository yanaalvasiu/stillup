import { useCallback, useState } from 'react'
import { Link, useParams } from 'react-router-dom'
import { api, ApiError } from './api'
import { ago, describe, usePoll, useChannelCount, useWorkspace, type Monitor } from './monitors'
import StateBadge from './StateBadge'
import { ErrorNote, Loading, btn, btnPrimary, inputClass } from './ui'
import { STATUS_HINT, STATUS_LABEL, STATUS_PILL, lasted, TRANSITION_LABEL, actorName, resolveNeedsConfirm, type IncidentDetail as Detail } from './incident'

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
  const channels = useChannelCount()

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

  if (loadError && !incident) return <ErrorNote onRetry={() => void load()}>{loadError}</ErrorNote>
  if (!incident) return <Loading />

  return (
    <>
      <Link to="/incidents" className="text-sm text-neutral-500 hover:text-neutral-900">← Incidents</Link>
      <div className="mt-3 flex flex-wrap items-center gap-3">
        <span className={`rounded-full border px-2 py-px text-xs font-medium ${STATUS_PILL[incident.status]}`}>{STATUS_LABEL[incident.status]}</span>
        <h1 className="text-xl font-semibold tracking-tight">
          <Link to={`/monitors/${incident.monitor_id}`} className="hover:underline">{monitor?.name ?? 'Unknown monitor'}</Link>
          <span className="font-normal text-neutral-500"> · <span className="capitalize">{incident.condition}</span></span>
        </h1>
      </div>
      <p className="mt-2 text-sm text-neutral-600">
        {incident.resolved_at ? `Lasted ${lasted(incident.started_at, incident.resolved_at)}, resolved ${ago(incident.resolved_at)}.` : `Started ${ago(incident.started_at)} and still going (${lasted(incident.started_at, null)}).`}
        {' '}Severity: {incident.severity}.
      </p>
      <ol aria-label="Progress" className="mt-4 flex items-center gap-2 text-xs">
        {(['open', 'acknowledged', 'resolved'] as const).map((st, n) => {
          const rank = { open: 0, acknowledged: 1, resolved: 2 }[incident.status]
          return (
            <li key={st} className="flex items-center gap-2" aria-current={st === incident.status ? 'step' : undefined}>
              {n > 0 && <span aria-hidden="true" className="h-px w-6 bg-neutral-300 sm:w-10" />}
              <span className={`rounded-full px-2.5 py-1 ${n <= rank ? 'bg-neutral-900 text-white' : 'border border-line text-neutral-500'}`}>{st === 'open' ? 'Opened' : STATUS_LABEL[st]}</span>
            </li>
          )
        })}
      </ol>
      {loadError && <div className="mt-3"><ErrorNote>{loadError}</ErrorNote></div>}

      {monitor && (
        <section className="mt-5 flex flex-wrap items-center gap-x-6 gap-y-2 rounded-2xl border border-line bg-white shadow-card px-4 py-3 text-sm">
          <StateBadge state={monitor.state} lastOutcome={monitor.last_check?.outcome} />
          <span className="min-w-0 break-all text-neutral-600">{monitor.method} {monitor.url}</span>
          {monitor.last_check && <span className="text-neutral-600">Last check: {describe(monitor.last_check)} · {ago(monitor.last_check.observed_at)}</span>}
          <span className="ml-auto flex flex-wrap gap-x-4">
            <Link to={`/monitors/${monitor.id}`} className="font-medium underline underline-offset-2">Monitor</Link>
            {channels === 0 && <Link to="/alerts" className="font-medium text-red-700 underline underline-offset-2">No alert channels: set up alerts</Link>}
          </span>
        </section>
      )}

      {canEdit && incident.status !== 'resolved' && (
        <section className="mt-6 rounded-2xl border border-line bg-white shadow-card p-4">
          <p className="text-sm text-neutral-600">{STATUS_HINT[incident.status]}</p>
          <label className="mt-3 block text-sm font-medium" htmlFor="incident-comment">Add a note to the timeline (optional)</label>
          <textarea
            id="incident-comment"
            value={comment}
            onChange={(e) => setComment(e.target.value)}
            maxLength={1000}
            rows={2}
            className={`${inputClass} mt-1`}
          />
          <div className="mt-3 flex flex-wrap gap-2">
            {incident.status === 'open' && (
              <button disabled={busy} onClick={() => void act('acknowledge')} className={btn}>Acknowledge</button>
            )}
            <button disabled={busy} onClick={() => void act('resolve')} className={btnPrimary}>Resolve</button>
          </div>
          {actionError && <div className="mt-3"><ErrorNote>{actionError}</ErrorNote></div>}
        </section>
      )}

      <section className="mt-6 rounded-2xl border border-line bg-white shadow-card p-4">
      <h2 className="text-sm font-medium text-neutral-500">Timeline</h2>
      <ol className="ml-1 mt-4 space-y-5 border-l border-neutral-200 pl-5">
        {incident.events.map((e, n) => (
          <li key={n} className="relative">
            <span aria-hidden="true" className={`absolute -left-[26px] top-1.5 size-2.5 rounded-full ${e.transition === 'resolved' ? 'bg-ok' : e.transition === 'acknowledged' ? 'bg-warn' : 'bg-bad'}`} />
            <p className="text-sm font-medium">{TRANSITION_LABEL[e.transition]} <span className="font-normal text-neutral-500">by {actorName(e)}</span></p>
            <p className="text-xs text-neutral-500">{new Date(e.occurred_at).toLocaleString()}</p>
            {e.comment && <p className="mt-1 whitespace-pre-line text-sm text-neutral-700">{e.comment}</p>}
          </li>
        ))}
      </ol>
      </section>
    </>
  )
}
