import { useCallback, useState } from 'react'
import { Link, useParams } from 'react-router-dom'
import { api, ApiError } from './api'
import { ago, describe, usePoll, useChannelCount, useWorkspace, type Monitor } from './monitors'
import StateBadge from './StateBadge'
import { ErrorNote, Loading, btn, btnPrimary, inputClass } from './ui'
import { STATUS_HINT, STATUS_LABEL, STATUS_PILL, lasted, TRANSITION_LABEL, actorName, resolveNeedsConfirm, type IncidentDetail as Detail } from './incident'

const card = 'rounded-2xl border border-line bg-white shadow-card'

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

  const duration = lasted(incident.started_at, incident.resolved_at)
  const stats = [
    { label: 'Severity', value: <span className="capitalize">{incident.severity}</span> },
    { label: 'Status', value: <span className={`rounded-full px-2.5 py-0.5 text-xs font-medium ${STATUS_PILL[incident.status]}`}>{STATUS_LABEL[incident.status]}</span> },
    { label: 'Started', value: <span className="text-base">{new Date(incident.started_at).toLocaleString()}</span> },
    { label: 'Duration', value: <span className="tabular-nums">{incident.resolved_at ? duration : `Ongoing ${lasted(incident.started_at, null)}`}</span> },
  ]

  return (
    <>
      <nav aria-label="Breadcrumb" className="text-sm text-neutral-500">
        <Link to="/incidents" className="hover:text-neutral-900">Incidents</Link>
        <span className="mx-2">›</span>
        <span className="text-neutral-900">{monitor?.name ?? 'Unknown monitor'}</span>
      </nav>

      <div className="mt-3 flex flex-wrap items-start gap-3">
        <div className="min-w-0 flex-1">
          <h1 className="text-2xl font-semibold tracking-tight">
            <Link to={`/monitors/${incident.monitor_id}`} className="hover:underline">{monitor?.name ?? 'Unknown monitor'}</Link>
            <span className="font-normal text-neutral-500"> · <span className="capitalize">{incident.condition}</span></span>
          </h1>
          <p className="mt-1 text-sm text-neutral-600">
            {incident.resolved_at ? `Lasted ${duration}, resolved ${ago(incident.resolved_at)}.` : `Started ${ago(incident.started_at)} and still going (${lasted(incident.started_at, null)}).`}
          </p>
        </div>
      </div>

      <dl className={`${card} mt-5 grid grid-cols-2 divide-x divide-y divide-line sm:grid-cols-4 sm:divide-y-0`}>
        {stats.map((s) => (
          <div key={s.label} className="px-5 py-4">
            <dt className="text-sm text-neutral-500">{s.label}</dt>
            <dd className="mt-1 font-medium text-neutral-900">{s.value}</dd>
          </div>
        ))}
      </dl>

      {loadError && <div className="mt-3"><ErrorNote>{loadError}</ErrorNote></div>}

      <div className="mt-5 grid items-start gap-5 lg:grid-cols-[minmax(0,1.6fr)_minmax(0,1fr)]">
        <div className="space-y-5">
          {canEdit && incident.status !== 'resolved' && (
            <section className={`${card} p-4`}>
              <p className="text-sm text-neutral-600">{STATUS_HINT[incident.status]}</p>
              <label className="mt-3 block text-sm font-medium" htmlFor="incident-comment">Add update (optional)</label>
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

          <section className={`${card} p-5`}>
            <h2 className="text-lg font-semibold tracking-tight">Updates</h2>
            <ol className="mt-5 space-y-6 border-l border-line pl-6">
              {incident.events.map((e, n) => (
                <li key={n} className="relative">
                  <span aria-hidden="true" className={`absolute -left-[31px] top-1.5 size-2.5 rounded-full ring-4 ring-white ${e.transition === 'resolved' ? 'bg-ok' : e.transition === 'acknowledged' ? 'bg-warn' : 'bg-bad'}`} />
                  <p className="text-sm font-medium">{TRANSITION_LABEL[e.transition]} <span className="font-normal text-neutral-500">by {actorName(e)}</span></p>
                  <p className="text-xs text-neutral-500">{new Date(e.occurred_at).toLocaleString()}</p>
                  {e.comment && <p className="mt-1.5 whitespace-pre-line text-sm text-neutral-700">{e.comment}</p>}
                </li>
              ))}
            </ol>
          </section>
        </div>

        <div className="space-y-5">
          <section className={`${card} p-5`}>
            <h2 className="text-lg font-semibold tracking-tight">Affected service</h2>
            {monitor ? (
              <div className="mt-4 flex items-start justify-between gap-3">
                <div className="min-w-0">
                  <Link to={`/monitors/${monitor.id}`} className="font-medium hover:underline">{monitor.name}</Link>
                  <p className="mt-0.5 break-all text-sm text-neutral-500">{monitor.method} {monitor.url}</p>
                </div>
                <StateBadge state={monitor.state} lastOutcome={monitor.last_check?.outcome} />
              </div>
            ) : <p className="mt-4 text-sm text-neutral-500">Monitor unavailable.</p>}
            {monitor?.last_check && <p className="mt-3 border-t border-line pt-3 text-sm text-neutral-600">Last check: {describe(monitor.last_check)} · {ago(monitor.last_check.observed_at)}</p>}
            {channels === 0 && <Link to="/alerts" className="mt-3 block text-sm font-medium text-red-700 underline underline-offset-2">No alert channels: set up alerts</Link>}
          </section>

          <section className={`${card} p-5`}>
            <h2 className="text-lg font-semibold tracking-tight">Resolution</h2>
            <p className="mt-3 text-sm text-neutral-600">
              {incident.resolved_at ? `Resolved ${new Date(incident.resolved_at).toLocaleString()}.` : 'Not resolved yet.'}
            </p>
          </section>
        </div>
      </div>
    </>
  )
}
