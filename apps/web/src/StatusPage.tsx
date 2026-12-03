import { useEffect, useState } from 'react'
import { useParams } from 'react-router-dom'
import { api, ApiError } from './api'
import { ago } from './monitors'

export type Day = 'ok' | 'degraded' | 'down' | 'maintenance' | 'unknown'
type DayRow = { start: string; status: Day; uptime_pct: number | null; downtime_seconds: number; latency_ms?: number | null }
export type Component = { name: string; state: Day; uptime_pct: number | null; buckets: DayRow[] }
export type Past = { title: string; started_at: string; resolved_at: string }
export type Range = '24h' | '7d' | '30d' | '90d'
const ranges: { id: Range; text: string; long: string }[] = [
  { id: '24h', text: '24 hours', long: 'Last 24 hours' },
  { id: '7d', text: '7 days', long: 'Last 7 days' },
  { id: '30d', text: '30 days', long: 'Last 30 days' },
  { id: '90d', text: '90 days', long: 'Last 90 days' },
]
export type Incident = { title: string; status: 'investigating' | 'acknowledged'; started_at: string }

const label: Record<Day, string> = { ok: 'Operational', degraded: 'Degraded', down: 'Outage', maintenance: 'Maintenance', unknown: 'No data' }
const bar: Record<Day, string> = { ok: 'bg-ok', degraded: 'bg-warn', down: 'bg-bad', maintenance: 'bg-sky-400', unknown: 'bg-neutral-200' }
const text: Record<Day, string> = { ok: 'text-emerald-600', degraded: 'text-amber-600', down: 'text-red-500', maintenance: 'text-sky-600', unknown: 'text-neutral-400' }

type Overall = { dot: string; headline: string; note: string }

function overall(list: Component[]): Overall {
  const n = list.length
  const bad = list.filter((c) => c.state === 'down').length
  const slow = list.filter((c) => c.state === 'degraded').length
  const maint = list.filter((c) => c.state === 'maintenance').length
  if (n === 0) return { dot: 'bg-neutral-300', headline: 'Nothing published yet', note: 'Status shows here once monitors are published to this page.' }
  if (maint === n) return { dot: 'bg-sky-400', headline: 'Under maintenance', note: `All ${n} service${n === 1 ? ' is' : 's are'} under planned maintenance.` }
  if (bad === n) return { dot: 'bg-bad', headline: 'Major outage', note: `All ${n} service${n === 1 ? ' is' : 's are'} down.` }
  if (bad > 0) return { dot: 'bg-bad', headline: 'Partial system outage', note: `${bad + slow} of ${n} services are affected.` }
  if (slow > 0) return { dot: 'bg-warn', headline: 'Degraded performance', note: `${slow} of ${n} service${n === 1 ? ' is' : 's are'} affected.` }
  if (maint > 0) return { dot: 'bg-sky-400', headline: 'Planned maintenance', note: `${maint} of ${n} service${n === 1 ? ' is' : 's are'} under maintenance.` }
  if (list.every((c) => c.state === 'unknown')) return { dot: 'bg-neutral-300', headline: 'Status unknown', note: 'No recent data.' }
  return { dot: 'bg-ok', headline: 'All systems operational', note: `All ${n} service${n === 1 ? ' is' : 's are'} running normally.` }
}

/** Dates are UTC days from the API; format them as UTC so a viewer's timezone cannot shift the label. */
function dayLabel(start: string) {
  const hourly = start.includes('T')
  return new Date(hourly ? start : `${start}T00:00:00Z`).toLocaleString('en', { month: 'short', day: 'numeric', ...(hourly && { hour: 'numeric', minute: '2-digit', timeZoneName: 'short' }), timeZone: 'UTC' })
}

function when(iso: string) {
  return new Date(iso).toLocaleString('en', { month: 'short', day: 'numeric', hour: 'numeric', minute: '2-digit', timeZone: 'UTC', timeZoneName: 'short' })
}

function duration(s: number) {
  if (s < 60) return `${s}s`
  const h = Math.floor(s / 3600)
  const m = Math.floor((s % 3600) / 60)
  return h ? `${h}h ${m}m` : `${m}m ${s % 60}s`
}

const RANK: Record<Day, number> = { unknown: 0, ok: 1, maintenance: 2, degraded: 3, down: 4 }

/** Merge `n` neighbouring buckets into one: worst status wins, downtime adds up, uptime averages over known buckets. */
function merge(rows: DayRow[], n: number): DayRow[] {
  const out: DayRow[] = []
  for (let k = 0; k < rows.length; k += n) {
    const g = rows.slice(k, k + n)
    const known = g.filter((r) => r.uptime_pct !== null)
    const lat = g.filter((r) => r.latency_ms != null)
    out.push({
      start: g[0].start,
      status: g.reduce<Day>((w, r) => (RANK[r.status] > RANK[w] ? r.status : w), 'unknown'),
      uptime_pct: known.length ? known.reduce((t, r) => t + r.uptime_pct!, 0) / known.length : null,
      downtime_seconds: g.reduce((t, r) => t + r.downtime_seconds, 0),
      latency_ms: lat.length ? Math.round(lat.reduce((t, r) => t + r.latency_ms!, 0) / lat.length) : undefined,
    })
  }
  return out
}

/** True below Tailwind's `sm` width; bars thinner than ~3px cannot be seen or touched. */
function useNarrow() {
  const [narrow, setNarrow] = useState(() => window.matchMedia('(max-width: 639px)').matches)
  useEffect(() => {
    const q = window.matchMedia('(max-width: 639px)')
    const on = () => setNarrow(q.matches)
    q.addEventListener('change', on)
    return () => q.removeEventListener('change', on)
  }, [])
  return narrow
}

/** One strip of day bars. Hover (or touch) a bar for that day's uptime and downtime. */
function Subscribe({ workspace }: { workspace: string }) {
  const [msg, setMsg] = useState('')
  const [busy, setBusy] = useState(false)
  const [open, setOpen] = useState(false)
  async function submit(e: React.FormEvent<HTMLFormElement>) {
    e.preventDefault()
    const email = String(new FormData(e.currentTarget).get('email'))
    setBusy(true)
    try {
      await api(`/status/${encodeURIComponent(workspace)}/subscribers`, 'POST', { email })
      setMsg('Check your email to confirm.')
    } catch (err) {
      setMsg(err instanceof ApiError && err.status === 429 ? 'Too many tries. Wait a minute.' : err instanceof ApiError && err.status === 422 ? 'Enter a valid email.' : 'Could not subscribe.')
    } finally {
      setBusy(false)
    }
  }
  if (!open) {
    return (
      <button type="button" onClick={() => setOpen(true)} className="ml-auto rounded-md border border-neutral-300 bg-white px-2.5 py-1 text-xs font-medium hover:bg-neutral-50 focus-visible:outline-2 focus-visible:outline-offset-2">
        Subscribe
      </button>
    )
  }
  return (
    <form onSubmit={submit} className="mt-3 ml-auto flex w-full max-w-xs items-center gap-1.5 text-xs">
      <input name="email" type="email" required autoFocus placeholder="you@example.com" aria-label="Email" className="min-w-0 flex-1 rounded-md border border-neutral-300 bg-white px-2.5 py-1 placeholder:text-neutral-400 focus:border-neutral-900 focus:outline-none focus:ring-2 focus:ring-neutral-900/10" />
      <button disabled={busy} className="rounded-md bg-neutral-900 px-2.5 py-1 font-medium text-white hover:bg-neutral-700 focus-visible:outline-2 focus-visible:outline-offset-2 disabled:opacity-50">Subscribe</button>
      <button type="button" onClick={() => setOpen(false)} className="rounded-md border border-neutral-300 bg-white px-2.5 py-1 font-medium hover:bg-neutral-50">Cancel</button>
      {msg && <p role="status" className="w-full text-xs text-neutral-500">{msg}</p>}
    </form>
  )
}

function Strip({ name, days: all, range }: { name: string; days: DayRow[]; range: Range }) {
  const narrow = useNarrow()
  const days = narrow && all.length > 48 ? merge(all, Math.ceil(all.length / 45)) : all
  const [i, setI] = useState<number | null>(null)
  const d = i === null ? null : days[i]
  const edge = i === null ? 'center' : i < 8 ? 'left' : i > days.length - 9 ? 'right' : 'center'
  return (
    <div className="relative mt-3" onPointerLeave={() => setI(null)}>
      <div className={`flex h-[26px] ${days.length > 60 ? 'gap-px' : 'gap-[2px]'}`} role="img" aria-label={`${name}: ${ranges.find((r) => r.id === range)!.long.toLowerCase()}`}>
        {days.map((x, k) => (
          <span
            key={x.start}
            onPointerEnter={() => setI(k)}
            onPointerDown={() => setI(k)}
            className={`flex-1 rounded-[2px] ${bar[x.status]} transition-opacity duration-150 ${i === k ? 'opacity-70' : ''}`}
          />
        ))}
      </div>
      {d && i !== null && (
        <div
          role="tooltip"
          style={{ left: edge === 'center' ? `${((i + 0.5) / days.length) * 100}%` : edge === 'left' ? 0 : undefined, right: edge === 'right' ? 0 : undefined }}
          className={`pointer-events-none absolute bottom-full z-10 mb-2 w-max max-w-[220px] rounded-lg border border-[#E5E7EB] bg-white px-3 py-2 text-xs ${edge === 'center' ? '-translate-x-1/2' : ''}`}
        >
          <div className="font-medium text-neutral-900">{dayLabel(d.start)}</div>
          {d.uptime_pct === null ? (
            <div className="text-neutral-500">{d.status === 'maintenance' ? 'Maintenance' : 'No data'}</div>
          ) : (
            <>
              <div className="text-neutral-500">{d.uptime_pct.toFixed(2)}% uptime</div>
              <div className="text-neutral-500">{d.downtime_seconds ? `Down ${duration(d.downtime_seconds)}` : 'No downtime'}</div>
              {d.latency_ms != null && <div className="text-neutral-500">{d.latency_ms} ms average</div>}
            </>
          )}
        </div>
      )}
    </div>
  )
}

export default function StatusPage() {
  const { workspace } = useParams()
  const [range, setRange] = useState<Range>('90d')
  const [data, setData] = useState<{ range?: Range; last_checked_at?: string | null; components: Component[]; incidents: Incident[]; history: Past[] } | null>(null)
  const [error, setError] = useState(false)
  const [reload, setReload] = useState(0)
  const [, setTick] = useState(0)
  useEffect(() => { const id = setInterval(() => setTick((t) => t + 1), 5000); return () => clearInterval(id) }, []) // keeps "checked 12s ago" moving between fetches

  useEffect(() => {
    let stale = false // a slower response for an earlier range must not overwrite the current one
    const load = () =>
      api<{ range?: Range; last_checked_at?: string | null; components: Component[]; incidents: Incident[]; history: Past[] }>(`/status/${workspace}?range=${range}`)
        .then((d) => { if (!stale) { setData(d!); setError(false) } })
        .catch((e) => { if (stale) return; if (e?.status === 404) { setData({ components: [], incidents: [], history: [] }); setError(false) } else setError(true) })
    void load()
    const refresh = () => { if (document.visibilityState === 'visible') void load() }
    const id = setInterval(refresh, 15000)
    document.addEventListener('visibilitychange', refresh) // catch up at once when the tab comes back
    return () => { stale = true; clearInterval(id); document.removeEventListener('visibilitychange', refresh) }
  }, [workspace, range, reload])

  if (data === null && !error) {
    return (
      <div className="min-h-screen bg-[#FAFAFA] px-4 py-10" role="status" aria-label="Loading">
        <div className="mx-auto max-w-[760px] space-y-4 rounded-[10px] border border-[#E5E7EB] bg-white p-5">
          <div className="h-8 w-2/3 animate-pulse rounded bg-neutral-100" />
          {[0, 1, 2].map((n) => <div key={n} className="h-20 animate-pulse rounded-[10px] bg-neutral-100" />)}
        </div>
      </div>
    )
  }
  const items = data?.components ?? []
  const shown = data?.range ?? range // labels follow the data on screen, not the button just clicked
  const loading = shown !== range
  const incidents = data?.incidents ?? []
  const history = data?.history ?? []
  const status = data === null ? { dot: 'bg-neutral-300', headline: 'Status unavailable', note: 'Could not load the status. Try again shortly.' } : overall(items)

  return (
    <div className="min-h-screen bg-[#FAFAFA] px-2 py-4 sm:px-4 sm:py-10">
      <div className="mx-auto max-w-[760px] rounded-[10px] border border-[#E5E7EB] bg-white px-4 pb-5 sm:px-5">
        <header className="flex flex-wrap items-center border-b border-[#E5E7EB] py-4">
          <h1 className="flex items-center gap-2 text-[15px] font-semibold tracking-tight text-neutral-900">
            <img src="/logo.png" alt="" className="size-6" />
            stillup status
          </h1>
          {workspace && data && data.components.length > 0 && <Subscribe workspace={workspace} />}
        </header>

        <section aria-live="polite" className="pt-6">
          <div className="flex items-center gap-2.5">
            <span className={`size-2.5 shrink-0 rounded-full ${status.dot}`} aria-hidden="true" />
            <h2 className="text-[20px] font-semibold leading-tight tracking-tight text-neutral-900">{status.headline}</h2>
          </div>
          <p className="mt-1.5 text-sm text-neutral-500">{status.note}</p>
          {data === null && <button type="button" onClick={() => setReload((n) => n + 1)} className="mt-2 rounded-md border border-neutral-300 bg-white px-2.5 py-1 text-xs font-medium hover:bg-neutral-50">Retry</button>}
          {data && <p className="text-sm text-neutral-500">{data.last_checked_at ? `Last checked ${ago(data.last_checked_at)}` : 'Not checked yet'}</p>}
        </section>

        {items.length > 0 && (
          <section className="mt-8">
            <div className="flex flex-wrap items-center justify-between gap-2">
              <h2 className="text-[15px] font-semibold text-neutral-900">Service status</h2>
              <div role="group" aria-label="Time range" className="flex max-w-full overflow-x-auto rounded-lg border border-[#E5E7EB] p-0.5 text-xs">
                {ranges.map((r) => (
                  <button
                    key={r.id}
                    type="button"
                    aria-pressed={range === r.id}
                    onClick={() => setRange(r.id)}
                    className={`shrink-0 rounded-md px-2.5 py-1.5 sm:py-1 ${range === r.id ? 'bg-neutral-900 text-white' : 'text-neutral-500 hover:text-neutral-900'}`}
                  >
                    {r.text}
                  </button>
                ))}
              </div>
            </div>
            <ul aria-busy={loading} className={`mt-3 divide-y divide-[#E5E7EB] rounded-[10px] border border-[#E5E7EB] px-3 transition-opacity sm:px-5 ${loading ? 'opacity-50' : ''}`}>
              {items.map((c, n) => (
                <li key={`${n}${c.name}`} className="py-5">
                  <div className="flex items-baseline justify-between gap-3">
                    <span className="min-w-0 truncate text-sm font-medium text-neutral-900">{c.name}</span>
                    <span className={`shrink-0 text-xs font-normal ${text[c.state]}`}>{label[c.state]}</span>
                  </div>
                  <Strip key={shown} name={c.name} days={c.buckets} range={shown} />
                  <div className="mt-2 flex justify-between text-xs text-neutral-500">
                    <span>{ranges.find((r) => r.id === shown)!.text} ago</span>
                    <span className="tabular-nums">{c.uptime_pct === null ? 'No uptime data' : `${c.uptime_pct.toFixed(2)}% uptime`}</span>
                    <span>{shown === '24h' || shown === '7d' ? 'Now' : 'Today'}</span>
                  </div>
                </li>
              ))}
            </ul>
            <ul className="mt-4 flex flex-wrap justify-center gap-x-4 gap-y-1 text-xs text-neutral-500" aria-label="Legend">
              {(['ok', 'degraded', 'down', 'maintenance', 'unknown'] as const).map((s) => (
                <li key={s} className="flex items-center gap-1.5">
                  <span className={`size-1.5 rounded-full ${bar[s]}`} aria-hidden="true" />
                  {label[s]}
                </li>
              ))}
            </ul>
          </section>
        )}

        {incidents.length > 0 && (
          <section className="mt-8">
            <h2 className="text-[15px] font-semibold text-neutral-900">Active incidents</h2>
            <ul className="mt-3 flex flex-col gap-3">
              {incidents.map((i) => (
                <li key={`${i.title}${i.started_at}`} className="rounded-[10px] border border-[#E5E7EB] px-5 py-4">
                  <div className="text-xs font-medium text-red-500">{i.status === 'investigating' ? 'Investigating' : 'Acknowledged'}</div>
                  <div className="mt-1 text-[15px] font-semibold text-neutral-900">{i.title}</div>
                  <div className="mt-0.5 text-sm text-neutral-500">
                    Started {when(i.started_at)}
                  </div>
                </li>
              ))}
            </ul>
          </section>
        )}

        {history.length > 0 && (
          <section className="mt-8">
            <h2 className="text-[15px] font-semibold text-neutral-900">Past incidents</h2>
            <ul className="mt-3 divide-y divide-[#E5E7EB] rounded-[10px] border border-[#E5E7EB] px-5">
              {history.map((i) => (
                <li key={`${i.title}${i.started_at}`} className="py-4">
                  <div className="text-sm font-medium text-neutral-900">{i.title}</div>
                  <div className="mt-0.5 text-xs text-neutral-500">
                    {when(i.started_at)} · resolved after {duration(Math.round((Date.parse(i.resolved_at) - Date.parse(i.started_at)) / 1000))}
                  </div>
                </li>
              ))}
            </ul>
          </section>
        )}

        <footer className="mt-8 border-t border-[#E5E7EB] pt-4 text-center text-xs text-neutral-500">
          Powered by <span className="font-semibold text-neutral-700">stillup</span>
          <p className="mt-1 text-neutral-400">Days with no data are never counted as uptime.</p>
        </footer>
      </div>
    </div>
  )
}
