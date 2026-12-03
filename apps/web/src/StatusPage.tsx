import { useEffect, useState } from 'react'
import { useParams } from 'react-router-dom'
import { Bell, CircleAlert, CircleCheck, CircleHelp, ChevronDown, Clock, RefreshCw, TriangleAlert, Wrench, type LucideIcon } from 'lucide-react'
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
const pillStyle: Record<Day, string> = { ok: 'bg-emerald-50 text-emerald-700', degraded: 'bg-amber-50 text-amber-700', down: 'bg-red-50 text-red-700', maintenance: 'bg-sky-50 text-sky-700', unknown: 'bg-neutral-100 text-neutral-500' }
const icon: Record<Day, { Icon: LucideIcon; tone: string }> = {
  ok: { Icon: CircleCheck, tone: 'text-emerald-600' }, degraded: { Icon: TriangleAlert, tone: 'text-amber-500' },
  down: { Icon: CircleAlert, tone: 'text-red-500' }, maintenance: { Icon: Wrench, tone: 'text-sky-500' }, unknown: { Icon: CircleHelp, tone: 'text-neutral-400' },
}

type Overall = { dot: string; tint: string; headline: string; note: string }

function overall(list: Component[]): Overall {
  const n = list.length
  const bad = list.filter((c) => c.state === 'down').length
  const slow = list.filter((c) => c.state === 'degraded').length
  const maint = list.filter((c) => c.state === 'maintenance').length
  if (n === 0) return { dot: 'bg-neutral-300', tint: 'border-line bg-white', headline: 'Nothing published yet', note: 'Status shows here once monitors are published to this page.' }
  if (maint === n) return { dot: 'bg-sky-400', tint: 'border-sky-100 bg-sky-50', headline: 'Under maintenance', note: `All ${n} service${n === 1 ? ' is' : 's are'} under planned maintenance.` }
  if (bad === n) return { dot: 'bg-bad', tint: 'border-red-100 bg-red-50', headline: 'Major outage', note: `All ${n} service${n === 1 ? ' is' : 's are'} down.` }
  if (bad > 0) return { dot: 'bg-bad', tint: 'border-red-100 bg-red-50', headline: 'Partial system outage', note: `${bad + slow} of ${n} services are affected.` }
  if (slow > 0) return { dot: 'bg-warn', tint: 'border-amber-100 bg-amber-50', headline: 'Degraded performance', note: `${slow} of ${n} service${n === 1 ? ' is' : 's are'} affected.` }
  if (maint > 0) return { dot: 'bg-sky-400', tint: 'border-sky-100 bg-sky-50', headline: 'Planned maintenance', note: `${maint} of ${n} service${n === 1 ? ' is' : 's are'} under maintenance.` }
  if (list.every((c) => c.state === 'unknown')) return { dot: 'bg-neutral-300', tint: 'border-line bg-white', headline: 'Status unknown', note: 'No recent data.' }
  return { dot: 'bg-ok', tint: 'border-line bg-white', headline: 'All systems operational', note: `All ${n} service${n === 1 ? ' is' : 's are'} running normally.` }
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
      <button type="button" onClick={() => setOpen(true)} className="ml-auto inline-flex items-center gap-2 rounded-xl border border-line bg-white px-3.5 py-2 text-sm font-medium shadow-card hover:bg-neutral-50 focus-visible:outline-2 focus-visible:outline-offset-2">
        <Bell className="size-4" aria-hidden="true" />
        Subscribe
      </button>
    )
  }
  return (
    <form onSubmit={submit} className="ml-auto flex w-full max-w-sm items-center gap-1.5 text-xs">
      <input name="email" type="email" required autoFocus placeholder="you@example.com" aria-label="Email" className="min-w-0 flex-1 rounded-xl border border-neutral-300 bg-white px-3 py-2 placeholder:text-neutral-400 focus:border-neutral-900 focus:outline-none focus:ring-2 focus:ring-neutral-900/10" />
      <button disabled={busy} className="rounded-xl bg-neutral-900 px-3 py-2 font-medium text-white hover:bg-neutral-700 focus-visible:outline-2 focus-visible:outline-offset-2 disabled:opacity-50">Subscribe</button>
      <button type="button" onClick={() => setOpen(false)} className="rounded-xl border border-neutral-300 bg-white px-3 py-2 font-medium hover:bg-neutral-50">Cancel</button>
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
      <div className={`flex h-7 ${days.length > 60 ? 'gap-px' : 'gap-[3px]'}`} role="img" aria-label={`${name}: ${ranges.find((r) => r.id === range)!.long.toLowerCase()}`}>
        {days.map((x, k) => (
          <span
            key={x.start}
            onPointerEnter={() => setI(k)}
            onPointerDown={() => setI(k)}
            className={`flex-1 rounded-full ${bar[x.status]} transition-opacity duration-150 ${i === k ? 'opacity-70' : ''}`}
          />
        ))}
      </div>
      {d && i !== null && (
        <div
          role="tooltip"
          style={{ left: edge === 'center' ? `${((i + 0.5) / days.length) * 100}%` : edge === 'left' ? 0 : undefined, right: edge === 'right' ? 0 : undefined }}
          className={`pointer-events-none absolute bottom-full z-10 mb-2 w-max max-w-[220px] rounded-xl border border-line bg-white px-3 py-2 text-xs shadow-lg ${edge === 'center' ? '-translate-x-1/2' : ''}`}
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
      <div className="min-h-screen bg-page px-3 py-6" role="status" aria-label="Loading">
        <div className="mx-auto max-w-[1100px] space-y-4">
          <div className="h-12 w-1/3 animate-pulse rounded-2xl bg-neutral-200/60" />
          {[0, 1, 2].map((n) => <div key={n} className="h-24 animate-pulse rounded-2xl bg-neutral-200/60" />)}
        </div>
      </div>
    )
  }
  const items = data?.components ?? []
  const shown = data?.range ?? range // labels follow the data on screen, not the button just clicked
  const loading = shown !== range
  const incidents = data?.incidents ?? []
  const history = data?.history ?? []
  const status = data === null ? { dot: 'bg-neutral-300', tint: 'border-line bg-white', headline: 'Status unavailable', note: 'Could not load the status. Try again shortly.' } : overall(items)
  const affected = items.filter((c) => c.state === 'down' || c.state === 'degraded').length
  const known = items.filter((c) => c.uptime_pct !== null)
  const avg = known.length ? known.reduce((t, c) => t + c.uptime_pct!, 0) / known.length : null
  const card = 'rounded-2xl border border-line bg-white shadow-card'

  return (
    <div className="min-h-screen bg-page px-3 py-4 sm:px-6 sm:py-8">
      <div className="mx-auto max-w-[1100px] space-y-4">
        <header className="flex flex-wrap items-center gap-3 px-1 py-1">
          <h1 className="flex items-center gap-2.5 text-xl tracking-tight text-neutral-900">
            <img src="/logo.png" alt="" className="size-8" />
            <span><span className="font-semibold">stillup</span> <span className="text-neutral-500">status</span></span>
          </h1>
          {workspace && data && data.components.length > 0 && <Subscribe workspace={workspace} />}
        </header>

        <section aria-live="polite" className={`rounded-2xl border px-5 py-4 ${status.tint}`}>
          <div className="flex items-center gap-3">
            <span className={`size-3 shrink-0 rounded-full ${status.dot}`} aria-hidden="true" />
            <h2 className="text-xl font-semibold leading-tight tracking-tight text-neutral-900">{status.headline}</h2>
            {data && <p className="ml-auto hidden text-sm text-neutral-500 lg:block">{data.last_checked_at ? `Last checked ${ago(data.last_checked_at)}` : 'Not checked yet'}</p>}
          </div>
          <p className="mt-1 pl-6 text-sm text-neutral-600">{status.note}</p>
          {data === null && <button type="button" onClick={() => setReload((n) => n + 1)} className="mt-2 ml-6 rounded-xl border border-neutral-300 bg-white px-3 py-1.5 text-xs font-medium hover:bg-neutral-50">Retry</button>}
        </section>
        {data && (
          <p className="flex items-center gap-1.5 px-1 text-sm text-neutral-500 lg:hidden">
            <RefreshCw className="size-3.5" aria-hidden="true" />
            {data.last_checked_at ? `Last checked ${ago(data.last_checked_at)}` : 'Not checked yet'}
          </p>
        )}

        {items.length > 0 && (
          <dl className={`${card} hidden grid-cols-[1.2fr_1fr_1fr_1fr_1fr] divide-x divide-line py-5 lg:grid`}>
            <div className="px-6"><dt className="font-semibold text-neutral-900">Overview</dt><dd className="mt-1 text-sm text-neutral-500">{ranges.find((r) => r.id === shown)!.long}</dd></div>
            <div className="px-6"><dt className="text-sm text-neutral-500">Services</dt><dd className="mt-1 text-3xl font-semibold tabular-nums">{items.length}</dd></div>
            <div className="px-6"><dt className="text-sm text-neutral-500">Operational</dt><dd className="mt-1 text-3xl font-semibold tabular-nums text-emerald-600">{items.filter((c) => c.state === 'ok').length}</dd></div>
            <div className="px-6"><dt className="text-sm text-neutral-500">Affected</dt><dd className="mt-1 text-3xl font-semibold tabular-nums">{affected}</dd></div>
            <div className="px-6"><dt className="text-sm text-neutral-500">Uptime</dt><dd className="mt-1 text-3xl font-semibold tabular-nums">{avg === null ? '—' : `${avg.toFixed(2)}%`}</dd></div>
          </dl>
        )}

        <div className="grid items-start gap-4 lg:grid-cols-[minmax(0,1.55fr)_minmax(0,1fr)]">
          <div className="space-y-4">
            {items.length > 0 && (
              <section className={`${card} px-5 py-5`}>
                <div className="flex flex-wrap items-center justify-between gap-2">
                  <h2 className="text-xl font-semibold tracking-tight text-neutral-900">Service status</h2>
                  <div className="relative">
                    <select
                      aria-label="Time range"
                      value={range}
                      onChange={(e) => setRange(e.target.value as Range)}
                      className="appearance-none rounded-xl border border-line bg-white py-2 pl-3.5 pr-9 text-sm text-neutral-700 shadow-card focus-visible:outline-2 focus-visible:outline-offset-2"
                    >
                      {ranges.map((r) => <option key={r.id} value={r.id}>{r.long}</option>)}
                    </select>
                    <ChevronDown className="pointer-events-none absolute right-3 top-1/2 size-4 -translate-y-1/2 text-neutral-500" aria-hidden="true" />
                  </div>
                </div>
                <ul aria-busy={loading} className={`mt-3 divide-y divide-line transition-opacity ${loading ? 'opacity-50' : ''}`}>
                  {items.map((c, n) => {
                    const { Icon, tone } = icon[c.state]
                    return (
                      <li key={`${n}${c.name}`} className="py-5 first:pt-2">
                        <div className="flex items-center gap-3">
                          <Icon className={`size-6 shrink-0 ${tone}`} aria-hidden="true" />
                          <span className="min-w-0 flex-1 truncate font-medium text-neutral-900">{c.name}</span>
                          <span className={`shrink-0 rounded-full px-3 py-1 text-sm font-medium ${pillStyle[c.state]}`}>{label[c.state]}</span>
                        </div>
                        <Strip key={shown} name={c.name} days={c.buckets} range={shown} />
                        <div className="mt-2 grid grid-cols-3 text-sm text-neutral-500">
                          <span>{ranges.find((r) => r.id === shown)!.text} ago</span>
                          <span className="text-center tabular-nums">{c.uptime_pct === null ? 'No uptime data' : `${c.uptime_pct.toFixed(2)}% uptime`}</span>
                          <span className="text-right">{shown === '24h' || shown === '7d' ? 'Now' : 'Today'}</span>
                        </div>
                      </li>
                    )
                  })}
                </ul>
                <ul className="mt-2 flex flex-wrap justify-center gap-x-6 gap-y-1.5 rounded-xl bg-neutral-50 px-4 py-3 text-sm text-neutral-600" aria-label="Legend">
                  {(['ok', 'degraded', 'down', 'maintenance', 'unknown'] as const).map((st) => (
                    <li key={st} className="flex items-center gap-2">
                      <span className={`size-3 rounded-[4px] ${bar[st]}`} aria-hidden="true" />
                      {label[st]}
                    </li>
                  ))}
                </ul>
              </section>
            )}

            {incidents.length > 0 && (
              <section>
                <h2 className="mb-3 px-1 text-xl font-semibold tracking-tight text-neutral-900">Active incidents</h2>
                <ul className="flex flex-col gap-3">
                  {incidents.map((i) => (
                    <li key={`${i.title}${i.started_at}`} className="rounded-2xl border border-red-100 bg-red-50 px-5 py-4 lg:border-line lg:bg-white lg:shadow-card">
                      <span className="inline-block rounded-full bg-red-100 px-3 py-1 text-xs font-medium text-red-700">{i.status === 'investigating' ? 'Investigating' : 'Acknowledged'}</span>
                      <div className="mt-2 text-lg font-semibold text-neutral-900">{i.title}</div>
                      <div className="mt-3 flex items-center gap-1.5 border-t border-line/70 pt-3 text-sm text-neutral-500">
                        <Clock className="size-4" aria-hidden="true" />
                        Started {when(i.started_at)}
                      </div>
                    </li>
                  ))}
                </ul>
              </section>
            )}
          </div>

          {history.length > 0 && (
            <section className={`${card} px-5 py-5`}>
              <h2 className="text-xl font-semibold tracking-tight text-neutral-900">Past incidents</h2>
              <ol className="mt-4 space-y-4 border-l border-line pl-5">
                {history.map((i) => (
                  <li key={`${i.title}${i.started_at}`} className="relative">
                    <span className="absolute -left-[25px] top-1.5 size-2 rounded-full bg-emerald-500 ring-4 ring-white" aria-hidden="true" />
                    <div className="text-sm text-neutral-500">{when(i.started_at)}</div>
                    <div className="mt-1 rounded-xl border border-line px-4 py-3">
                      <div className="flex flex-wrap items-center gap-2">
                        <span className="font-medium text-neutral-900">{i.title}</span>
                        <span className="rounded-full bg-emerald-50 px-2.5 py-0.5 text-xs font-medium text-emerald-700">Resolved</span>
                      </div>
                      <div className="mt-1 text-sm text-neutral-500">Resolved after {duration(Math.round((Date.parse(i.resolved_at) - Date.parse(i.started_at)) / 1000))}</div>
                    </div>
                  </li>
                ))}
              </ol>
            </section>
          )}
        </div>

        <footer className="border-t border-line pt-5 text-center text-sm text-neutral-500">
          <span className="inline-flex items-center gap-2">Powered by <img src="/logo.png" alt="" className="size-5" /><span className="font-semibold text-neutral-800">stillup</span></span>
          <p className="mt-1 text-xs text-neutral-400">Days with no data are never counted as uptime.</p>
        </footer>
      </div>
    </div>
  )
}
