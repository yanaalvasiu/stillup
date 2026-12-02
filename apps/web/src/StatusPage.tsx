import { useEffect, useState } from 'react'
import { useParams } from 'react-router-dom'
import { api } from './api'

export type Day = 'ok' | 'degraded' | 'down' | 'unknown'
export type Component = { name: string; state: Day; uptime_pct: number | null; days: { date: string; status: Day }[] }

const label: Record<Day, string> = { ok: 'Operational', degraded: 'Degraded', down: 'Outage', unknown: 'No data' }
const bar: Record<Day, string> = { ok: 'bg-ok', degraded: 'bg-warn', down: 'bg-bad', unknown: 'bg-neutral-200' }
const badge: Record<Day, string> = {
  ok: 'bg-emerald-50 text-emerald-700',
  degraded: 'bg-amber-50 text-amber-700',
  down: 'bg-red-50 text-red-700',
  unknown: 'bg-neutral-100 text-neutral-500',
}
const iconBg: Record<Day, string> = { ok: 'bg-ok text-white', degraded: 'bg-warn text-white', down: 'bg-bad text-white', unknown: 'border border-neutral-300 text-neutral-400' }
const path: Record<Day, string> = { ok: 'M5 12l4 4 10-10', degraded: 'M12 7v6m0 4h.01', down: 'M7 7l10 10M17 7L7 17', unknown: 'M7 12h10' }

type Overall = { dot: string; text: string; headline: string; note: string }

function overall(list: Component[]): Overall {
  const states = list.map((c) => c.state)
  if (list.length === 0) return { dot: 'bg-neutral-300', text: 'No components', headline: 'No components published yet', note: 'This page shows live status once monitors are published to it.' }
  if (states.includes('down')) return { dot: 'bg-bad', text: 'Outage', headline: 'Some systems are down', note: 'We are investigating.' }
  if (states.includes('degraded')) return { dot: 'bg-warn', text: 'Degraded', headline: 'Some systems are degraded', note: 'We are looking into it.' }
  if (states.every((s) => s === 'unknown')) return { dot: 'bg-neutral-300', text: 'No data', headline: 'Status unknown', note: 'No recent data.' }
  return { dot: 'bg-ok', text: 'All operational', headline: 'All systems operational', note: 'Everything is running normally.' }
}

/** Dates are UTC days from the API; format them as UTC so a viewer's timezone cannot shift the label. */
function dayLabel(date: string) {
  return new Date(`${date}T00:00:00Z`).toLocaleDateString('en', { month: 'short', day: 'numeric', timeZone: 'UTC' })
}

function Card({ title, aside, children }: { title: string; aside?: React.ReactNode; children: React.ReactNode }) {
  return (
    <section className="overflow-hidden rounded-2xl border border-neutral-200 bg-white shadow-sm">
      <header className="flex items-center justify-between border-b border-neutral-200 px-5 py-4">
        <h2 className="font-semibold tracking-tight">{title}</h2>
        {aside}
      </header>
      {children}
    </section>
  )
}

function Tile({ value, caption, tone }: { value: string | number; caption: string; tone: string }) {
  return (
    <div className={`rounded-xl px-3 py-3 text-center ${tone}`}>
      <div className="font-mono text-xl font-semibold tabular-nums">{value}</div>
      <div className="mt-1 text-[10px] font-medium uppercase tracking-wider opacity-70">{caption}</div>
    </div>
  )
}

export default function StatusPage() {
  const { workspace } = useParams()
  const [list, setList] = useState<Component[] | null>(null)
  const [error, setError] = useState(false)

  useEffect(() => {
    const load = () =>
      api<{ components: Component[] }>(`/status/${workspace}`)
        .then((d) => { setList(d!.components); setError(false) })
        .catch((e) => { if (e?.status === 404) { setList([]); setError(false) } else setError(true) })
    void load()
    const id = setInterval(() => { if (document.visibilityState === 'visible') void load() }, 60000)
    return () => clearInterval(id)
  }, [workspace])

  if (list === null && !error) return <p role="status" className="p-12 text-center text-sm text-neutral-500">Loading…</p>
  const items = list ?? []
  const status = list === null ? { dot: 'bg-neutral-300', text: 'Unavailable', headline: 'Status unavailable', note: 'Could not load the status. Try again shortly.' } : overall(items)

  const count = (s: Day) => items.filter((c) => c.state === s).length
  const ok = count('ok')
  const share = items.length ? Math.round((ok / items.length) * 100) : 0
  const known = items.filter((c) => c.uptime_pct !== null)
  const avg = known.length ? known.reduce((n, c) => n + c.uptime_pct!, 0) / known.length : null
  const allDays = items.flatMap((c) => c.days)
  const daysWith = (s: Day) => allDays.filter((d) => d.status === s).length

  return (
    <div className="min-h-screen bg-neutral-100 px-4 py-10">
      <div className="mx-auto flex max-w-2xl flex-col gap-5">
        <h1 className="flex items-center gap-2.5 text-lg font-semibold tracking-tight">
          <img src="/logo.png" alt="" className="size-7" />
          stillup status
        </h1>

        <section aria-live="polite" className="px-1">
          <h2 className="text-3xl font-semibold tracking-tight">{status.headline}</h2>
          <p className="mt-1 text-neutral-500">{status.note}</p>
        </section>

        {items.length > 0 && (
          <>
            <Card
              title="Current status"
              aside={
                <span className="inline-flex items-center gap-1.5 rounded-full bg-neutral-100 px-3 py-1 text-[11px] font-semibold uppercase tracking-wide text-neutral-700">
                  <span className={`size-1.5 rounded-full ${status.dot}`} aria-hidden="true" />
                  {status.text}
                </span>
              }
            >
              <ol className="px-5 py-4">
                {items.map((c, i) => (
                  <li key={c.name} className="relative flex gap-4 pb-6 last:pb-1">
                    {i < items.length - 1 && <span className="absolute left-[13px] top-8 bottom-0 w-px bg-neutral-200" aria-hidden="true" />}
                    <span className={`z-10 grid size-7 shrink-0 place-items-center rounded-full ${iconBg[c.state]}`} aria-hidden="true">
                      <svg viewBox="0 0 24 24" className="size-4" fill="none" stroke="currentColor" strokeWidth="2.5" strokeLinecap="round" strokeLinejoin="round"><path d={path[c.state]} /></svg>
                    </span>
                    <div className="min-w-0 flex-1">
                      <div className="flex flex-wrap items-center gap-2">
                        <span className="font-medium">{c.name}</span>
                        <span className={`rounded-full px-2 py-0.5 text-[10px] font-semibold uppercase tracking-wide ${badge[c.state]}`}>{label[c.state]}</span>
                        <span className="ml-auto font-mono text-sm tabular-nums text-neutral-500">{c.uptime_pct === null ? 'N/A' : `${c.uptime_pct.toFixed(2)}%`}</span>
                      </div>
                      <div className="mt-2.5 flex h-6 items-end gap-[2px]" role="img" aria-label={`${c.name}: last ${c.days.length} days`}>
                        {c.days.map((d) => (
                          <span key={d.date} title={`${dayLabel(d.date)}: ${label[d.status]}`} className={`flex-1 rounded-full ${bar[d.status]} ${d.status === 'ok' ? 'h-4' : 'h-6'}`} />
                        ))}
                      </div>
                    </div>
                  </li>
                ))}
              </ol>
              <div className="border-t border-neutral-200 px-5 py-4">
                <h3 className="text-[11px] font-medium uppercase tracking-wider text-neutral-500">Overview</h3>
                <div className="mt-3 grid grid-cols-3 gap-3">
                  <Tile value={ok} caption="Operational" tone="bg-emerald-50 text-emerald-700" />
                  <Tile value={count('degraded') + count('down')} caption="Affected" tone={count('down') ? 'bg-red-50 text-red-700' : count('degraded') ? 'bg-amber-50 text-amber-700' : 'bg-neutral-100 text-neutral-600'} />
                  <Tile value={count('unknown')} caption="No data" tone="bg-neutral-100 text-neutral-600" />
                </div>
                <div className="mt-4 h-1.5 overflow-hidden rounded-full bg-neutral-200" role="progressbar" aria-valuenow={share} aria-valuemin={0} aria-valuemax={100} aria-label="Components operational">
                  <div className="h-full rounded-full bg-ok" style={{ width: `${share}%` }} />
                </div>
                <div className="mt-2 flex justify-between text-[11px] font-medium uppercase tracking-wider text-neutral-500">
                  <span>{ok} of {items.length} operational</span>
                  <span>{share}% operational</span>
                </div>
              </div>
            </Card>

            <Card title="Last 90 days" aside={<span className="text-[11px] font-medium uppercase tracking-wider text-neutral-500">{items.length} component{items.length === 1 ? '' : 's'}</span>}>
              <div className="grid grid-cols-3 gap-3 p-5">
                <Tile value={avg === null ? 'N/A' : `${avg.toFixed(2)}%`} caption="Avg uptime" tone="bg-emerald-50 text-emerald-700" />
                <Tile value={daysWith('down')} caption="Outage days" tone={daysWith('down') ? 'bg-red-50 text-red-700' : 'bg-neutral-100 text-neutral-600'} />
                <Tile value={daysWith('unknown')} caption="No-data days" tone="bg-neutral-100 text-neutral-600" />
              </div>
            </Card>
          </>
        )}

        <footer className="flex items-center justify-between px-1 pb-4 pt-6 text-xs text-neutral-500">
          <span>Powered by stillup</span>
          <span>Periods with no data are shown as unknown, never as uptime.</span>
        </footer>
      </div>
    </div>
  )
}
