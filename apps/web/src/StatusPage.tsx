import { useEffect, useState } from 'react'
import { useParams } from 'react-router-dom'
import { api } from './api'

export type Day = 'ok' | 'degraded' | 'down' | 'unknown'
export type Component = { name: string; state: Day; uptime_pct: number | null; days: { date: string; status: Day }[] }

const label: Record<Day, string> = { ok: 'Operational', degraded: 'Degraded', down: 'Outage', unknown: 'No data' }
const bar: Record<Day, string> = { ok: 'bg-ok', degraded: 'bg-warn', down: 'bg-bad', unknown: 'bg-neutral-200' }
const text: Record<Day, string> = { ok: 'text-emerald-600', degraded: 'text-amber-600', down: 'text-red-500', unknown: 'text-neutral-400' }
const ring: Record<Day, string> = { ok: 'border-emerald-500 text-emerald-600', degraded: 'border-amber-500 text-amber-600', down: 'border-red-500 text-red-500', unknown: 'border-neutral-300 text-neutral-400' }
const glyph: Record<Day, string> = { ok: 'M5 12.5l4.5 4.5L19 7.5', degraded: 'M12 6v7m0 4.5h.01', down: 'M12 6v7m0 4.5h.01', unknown: 'M7 12h10' }

type Overall = { dot: string; headline: string; note: string }

function overall(list: Component[]): Overall {
  const states = list.map((c) => c.state)
  if (list.length === 0) return { dot: 'bg-neutral-300', headline: 'Nothing published yet', note: 'Status shows here once monitors are published to this page.' }
  if (states.includes('down')) return { dot: 'bg-bad', headline: 'Some systems are down', note: 'We are investigating.' }
  if (states.includes('degraded')) return { dot: 'bg-warn', headline: 'Some systems are degraded', note: 'We are looking into it.' }
  if (states.every((s) => s === 'unknown')) return { dot: 'bg-neutral-300', headline: 'Status unknown', note: 'No recent data.' }
  return { dot: 'bg-ok', headline: 'All systems operational', note: 'Everything is running normally.' }
}

/** Dates are UTC days from the API; format them as UTC so a viewer's timezone cannot shift the label. */
function dayLabel(date: string) {
  return new Date(`${date}T00:00:00Z`).toLocaleDateString('en', { month: 'short', day: 'numeric', timeZone: 'UTC' })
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
  const status = list === null ? { dot: 'bg-neutral-300', headline: 'Status unavailable', note: 'Could not load the status. Try again shortly.' } : overall(items)

  return (
    <div className="min-h-screen bg-[#f5f5f7] px-5 py-12">
      <div className="mx-auto max-w-2xl">
        <h1 className="flex items-center gap-2 text-[15px] font-semibold tracking-tight text-neutral-900">
          <img src="/logo.png" alt="" className="size-6" />
          stillup status
        </h1>

        <section aria-live="polite" className="mt-12">
          <div className="flex items-center gap-3">
            <span className={`size-2.5 shrink-0 rounded-full ${status.dot}`} aria-hidden="true" />
            <h2 className="text-[28px] font-semibold leading-tight tracking-tight text-neutral-900">{status.headline}</h2>
          </div>
          <p className="mt-1.5 pl-[22px] text-[15px] text-neutral-500">{status.note}</p>
        </section>

        {items.length > 0 && (
          <section className="mt-10 overflow-hidden rounded-2xl border border-neutral-200 bg-white px-5 pb-1 pt-5 shadow-[0_1px_2px_rgba(0,0,0,0.04)]">
            <div className="flex items-baseline justify-between">
              <h2 className="text-lg font-semibold tracking-tight text-neutral-900">Overview</h2>
              <span className="text-sm text-neutral-500">Last 90 days</span>
            </div>
            <dl className="mt-4 grid grid-cols-3 gap-4 border-b border-neutral-200 pb-5">
              <div>
                <dt className="text-sm text-neutral-500">Services</dt>
                <dd className="mt-1 text-2xl font-semibold tabular-nums text-neutral-900">{items.length}</dd>
              </div>
              <div>
                <dt className="text-sm text-neutral-500">Operational</dt>
                <dd className="mt-1 text-2xl font-semibold tabular-nums text-emerald-600">{items.filter((c) => c.state === 'ok').length}</dd>
              </div>
              <div>
                <dt className="text-sm text-neutral-500">Affected</dt>
                <dd className={`mt-1 text-2xl font-semibold tabular-nums ${items.some((c) => c.state === 'down' || c.state === 'degraded') ? 'text-red-500' : 'text-neutral-300'}`}>
                  {items.filter((c) => c.state === 'down' || c.state === 'degraded').length}
                </dd>
              </div>
            </dl>
            <ul className="divide-y divide-neutral-200">
              {items.map((c) => (
                <li key={c.name} className="py-5">
                  <div className="flex items-center gap-3">
                    <span className={`grid size-[18px] shrink-0 place-items-center rounded-full border-[1.5px] ${ring[c.state]}`} aria-hidden="true">
                      <svg viewBox="0 0 24 24" className="size-2.5" fill="none" stroke="currentColor" strokeWidth="3.5" strokeLinecap="round" strokeLinejoin="round"><path d={glyph[c.state]} /></svg>
                    </span>
                    <span className="min-w-0 flex-1 truncate text-[15px] font-semibold text-neutral-900">{c.name}</span>
                    <span className={`shrink-0 text-[15px] font-medium ${text[c.state]}`}>{label[c.state]}</span>
                  </div>
                  <div className="mt-4 flex h-6 gap-[2px]" role="img" aria-label={`${c.name}: last ${c.days.length} days`}>
                    {c.days.map((d) => (
                      <span
                        key={d.date}
                        title={`${dayLabel(d.date)}: ${label[d.status]}`}
                        className={`flex-1 rounded-[2px] ${bar[d.status]} transition-opacity duration-150 [@media(hover:hover)]:hover:opacity-70`}
                      />
                    ))}
                  </div>
                  <div className="mt-2.5 flex justify-between text-[13px] text-neutral-500">
                    <span>{c.days.length} days ago</span>
                    <span className="tabular-nums">{c.uptime_pct === null ? 'No uptime data' : `${c.uptime_pct.toFixed(2)}% uptime`}</span>
                    <span>Today</span>
                  </div>
                </li>
              ))}
            </ul>
          </section>
        )}

        <footer className="mt-10 flex items-center justify-between text-xs text-neutral-400">
          <span>Powered by stillup</span>
          <span>Days with no data are never counted as uptime.</span>
        </footer>
      </div>
    </div>
  )
}
