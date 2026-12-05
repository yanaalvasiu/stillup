import { useCallback, useState } from 'react'
import { Link, useNavigate, useParams } from 'react-router-dom'
import { api, ApiError } from './api'
import LatencyChart from './LatencyChart'
import StateBadge from './StateBadge'
import { ago, describe, usePoll, useChannelCount, useWorkspace, type Availability, type Check, type Monitor } from './monitors'
import { Loading, ErrorNote, btn as btnBase, btnPrimary } from './ui'
import { STATUS_DOT, STATUS_LABEL, usePagedIncidents } from './incident'

type Detail = Monitor & { availability_24h: Availability }
type Window = { id: string; starts_at: string; ends_at: string; note: string | null }

const btn = btnBase
const field = 'flex flex-col gap-1.5 text-sm font-medium text-neutral-800'
const control = 'block w-full rounded-xl border border-neutral-300 bg-white px-3 py-2 text-sm font-normal text-neutral-900 shadow-sm focus:border-neutral-900 focus:outline-none focus:ring-2 focus:ring-neutral-900/10'
const pct = (v: number | null) => (v === null ? 'N/A' : `${v.toFixed(v === 100 ? 0 : 2)}%`)
const hms = (s: number) => (s >= 3600 ? `${(s / 3600).toFixed(1)} h` : s >= 60 ? `${Math.round(s / 60)} min` : `${s} s`)

export default function MonitorDetail() {
  const { id } = useParams()
  const { ws, canEdit } = useWorkspace()
  const navigate = useNavigate()
  const wsId = ws?.id
  const [m, setM] = useState<Detail | null>(null)
  const [checks, setChecks] = useState<Check[]>([])
  const [windows, setWindows] = useState<Window[]>([])
  const [form, setForm] = useState({ from: '', to: '', note: '' })
  const [error, setError] = useState('')
  const [busy, setBusy] = useState(false)
  const base = `/workspaces/${wsId}/monitors/${id}`
  const channels = useChannelCount()
  const incidents = usePagedIncidents(wsId, '', id)
  usePoll(incidents.load)

  const load = useCallback(async () => {
    if (!wsId) return
    try {
      const [detail, page, wins] = await Promise.all([api<Detail>(base), api<Check[]>(`${base}/checks?limit=100`), api<Window[]>(`${base}/maintenance-windows`)])
      setM(detail)
      setChecks(page ?? [])
      setWindows(wins ?? [])
      setError('')
    } catch (e) {
      setError(e instanceof ApiError && e.status === 404 ? 'Monitor not found.' : 'Could not load this monitor.')
    }
  }, [wsId, base])
  usePoll(load)

  async function act(action: () => Promise<unknown>) {
    setBusy(true)
    setError('')
    try {
      await action()
    } catch (e) {
      setError(e instanceof ApiError ? e.message : 'Could not reach the server.')
    } finally {
      setBusy(false)
    }
  }

  if (!m) return error ? <ErrorNote onRetry={() => void load()}>{error}</ErrorNote> : <Loading />
  const a = m.availability_24h
  const active = incidents.items?.find((i) => i.status !== 'resolved')

  return (
    <>
      <p className="text-sm"><Link to="/" className="text-neutral-500 hover:text-neutral-900">← Overview</Link></p>
      <div className="mt-2 flex flex-wrap items-center gap-3">
        <h1 className="text-lg font-semibold tracking-tight md:text-2xl">{m.name}</h1>
        <StateBadge state={m.state} lastOutcome={m.last_check?.outcome} />
        <span className="rounded-full border border-line px-2 py-0.5 text-xs text-neutral-500">{m.published ? 'On status page' : 'Not on status page'}</span>
        {canEdit && (
          <div className="flex w-full gap-2 md:ml-auto md:w-auto [&>*]:flex-1 md:[&>*]:flex-none">
            <Link to={`/monitors/${m.id}/edit`} className={btn}>Edit</Link>
            <button type="button" disabled={busy} className={btn} onClick={() => void act(async () => { await api(`${base}/${m.enabled ? 'pause' : 'resume'}`, 'POST'); await load() })}>
              {m.enabled ? 'Pause' : 'Resume'}
            </button>
            <button
              type="button"
              disabled={busy}
              className={`${btn} hover:text-red-700`}
              onClick={() => confirm(`Delete ${m.name}? Its checks and incidents are removed permanently.`) && void act(async () => { await api(base, 'DELETE'); navigate('/') })}
            >
              Delete
            </button>
          </div>
        )}
      </div>
      <p className="mt-1 break-all text-sm text-neutral-500">{m.method} {m.url} · every {m.interval_seconds}s · OK {m.status_min}–{m.status_max}</p>
      {error && <div className="mt-3"><ErrorNote>{error}</ErrorNote></div>}

      {(m.state === 'down' || active) && (
        <div className="mt-4 flex flex-wrap items-center gap-x-4 gap-y-2 rounded-2xl border border-red-200 bg-red-50 px-4 py-3 text-sm text-red-800">
          <span className="font-medium">{m.state === 'down' ? 'This monitor is down.' : 'An incident is still open.'}</span>
          {m.last_check && <span>{describe(m.last_check)}</span>}
          <span className="ml-auto flex flex-wrap gap-x-4">
            {active && <Link to={`/incidents/${active.id}`} className="font-medium underline underline-offset-2">Open incident</Link>}
            {channels === 0 && <Link to="/alerts" className="font-medium underline underline-offset-2">Set up alerts</Link>}
          </span>
        </div>
      )}

      <dl className="mt-5 grid grid-cols-2 divide-x divide-y divide-line rounded-2xl border border-line bg-white shadow-card md:grid-cols-4 md:divide-y-0">
        {[['Uptime, 24h', pct(a.uptime_pct)], ['Coverage', pct(a.coverage_pct)], ['Downtime', hms(a.downtime_seconds)], ['Unknown time', hms(a.unknown_seconds)]].map(([k, v]) => (
          <div key={k} className="px-4 py-3 md:px-5 md:py-4"><dt className="text-xs text-neutral-500 md:text-sm">{k}</dt><dd className="text-xl font-semibold tabular-nums md:text-2xl">{v}</dd></div>
        ))}
      </dl>
      <p className="mt-2 text-xs text-neutral-500">Gaps in observation count as unknown, never as uptime.</p>

      <section className="mt-5 rounded-2xl border border-line bg-white p-4 shadow-card md:p-5">
        <h2 className="text-base font-semibold tracking-tight">Response time</h2>
        <div className="mt-2"><LatencyChart checks={checks} intervalSeconds={m.interval_seconds} /></div>
      </section>

      <section className="mt-5 rounded-2xl border border-line bg-white p-4 shadow-card md:p-5">
      <h2 className="text-base font-semibold tracking-tight">Incidents</h2>
      {incidents.error && <p role="alert" className="mt-2 text-sm text-red-700">{incidents.error}</p>}
      {incidents.items?.length === 0 && <p className="mt-2 text-sm text-neutral-500">No incidents. An incident opens after 3 failed checks in a row.</p>}
      {incidents.items && incidents.items.length > 0 && (
        <ul className="mt-2 divide-y divide-line">
          {incidents.items.slice(0, 10).map((i) => (
            <li key={i.id}>
              <Link to={`/incidents/${i.id}`} className="flex items-center gap-4 py-2 text-sm hover:bg-neutral-50">
                <span className="inline-flex w-28 shrink-0 items-center gap-1.5 md:w-36">
                  <span aria-hidden="true" className={`size-2 rounded-full ${STATUS_DOT[i.status]}`} />
                  {STATUS_LABEL[i.status]}
                </span>
                <span className="capitalize text-neutral-500">{i.condition}</span>
                <span className="ml-auto text-neutral-500">Started {ago(i.started_at)}</span>
              </Link>
            </li>
          ))}
        </ul>
      )}
      </section>

      <section className="mt-5 rounded-2xl border border-line bg-white p-4 shadow-card md:p-5">
      <h2 className="text-base font-semibold tracking-tight">Recent checks</h2>
      {checks.length === 0 ? (
        <p className="mt-2 text-sm text-neutral-500">No checks yet.</p>
      ) : (
        <div className="mt-2 overflow-x-auto">
          <table className="w-full text-left text-sm">
            <caption className="sr-only">Most recent checks, newest first</caption>
            <thead className="text-xs text-neutral-500"><tr><th className="py-2 font-medium">When</th><th className="font-medium">Result</th><th className="font-medium">Detail</th><th className="text-right font-medium">Time</th></tr></thead>
            <tbody className="divide-y divide-line">
              {checks.slice(0, 20).map((c) => (
                <tr key={c.id}>
                  <td className="py-2 text-neutral-500" title={new Date(c.observed_at).toLocaleString()}>{ago(c.observed_at)}</td>
                  <td className={c.outcome === 'down' ? 'text-red-700' : ''}>{c.outcome === 'up' ? 'Up' : c.outcome === 'down' ? 'Down' : 'Could not run'}</td>
                  <td className="text-neutral-500">{describe(c)}</td>
                  <td className="text-right tabular-nums">{c.outcome === 'unknown' ? '–' : `${c.total_ms} ms`}</td>
                </tr>
              ))}
            </tbody>
          </table>
        </div>
      )}
      </section>
      <details className="mt-5 rounded-2xl border border-line bg-white shadow-card p-4">
        <summary className="cursor-pointer text-sm font-medium text-neutral-700">Maintenance{windows.length > 0 && ` · ${windows.length}`}</summary>
      <p className="mt-1 text-xs text-neutral-500">Time in a window is left out of uptime and downtime. It must start now or later and last at most 7 days.</p>
      {windows.length === 0 ? (
        <p className="mt-2 text-sm text-neutral-500">No upcoming maintenance.</p>
      ) : (
        <ul className="mt-2 divide-y divide-neutral-100 text-sm">
          {windows.map((w) => (
            <li key={w.id} className="flex items-center justify-between gap-3 py-1.5">
              <span>
                {new Date(w.starts_at).toLocaleString()} – {new Date(w.ends_at).toLocaleString()}
                {w.note && <span className="text-neutral-500"> · {w.note}</span>}
              </span>
              {canEdit && new Date(w.starts_at) <= new Date() && (
                <button type="button" disabled={busy} className="text-neutral-500 hover:text-red-700" onClick={() => void act(async () => { await api(`${base}/maintenance-windows/${w.id}/end`, 'POST'); await load() })}>
                  End now
                </button>
              )}
              {canEdit && new Date(w.starts_at) > new Date() && (
                <button type="button" disabled={busy} className="text-neutral-500 hover:text-red-700" onClick={() => void act(async () => { await api(`${base}/maintenance-windows/${w.id}`, 'DELETE'); await load() })}>
                  Cancel
                </button>
              )}
            </li>
          ))}
        </ul>
      )}
      {canEdit && (
        <form
          className="mt-3 flex flex-wrap items-end gap-3"
          onSubmit={(e) => {
            e.preventDefault()
            void act(async () => {
              await api(`${base}/maintenance-windows`, 'POST', { starts_at: new Date(form.from).toISOString(), ends_at: new Date(form.to).toISOString(), note: form.note || null })
              setForm({ from: '', to: '', note: '' })
              await load()
            })
          }}
        >
          <label className={field}>Start<input required type="datetime-local" value={form.from} onChange={(e) => setForm({ ...form, from: e.target.value })} className={control} /></label>
          <label className={field}>End<input required type="datetime-local" value={form.to} onChange={(e) => setForm({ ...form, to: e.target.value })} className={control} /></label>
          <label className={`${field} min-w-48 flex-1`}>Note (private)<input maxLength={255} value={form.note} onChange={(e) => setForm({ ...form, note: e.target.value })} className={control} /></label>
          <button type="submit" disabled={busy} className={btnPrimary}>Schedule</button>
        </form>
      )}

      </details>
    </>
  )
}
