import { useEffect, useState } from 'react'
import { useParams } from 'react-router-dom'
import { api } from './api'

export type Day = 'ok' | 'degraded' | 'down' | 'unknown'
export type Component = { name: string; state: Day; uptime_pct: number | null; days: { date: string; status: Day }[] }

const label: Record<Day, string> = { ok: 'Operational', degraded: 'Degraded', down: 'Outage', unknown: 'No data' }
const bar: Record<Day, string> = { ok: 'bg-ok', degraded: 'bg-warn', down: 'bg-bad', unknown: 'bg-neutral-200' }
const tag: Record<Day, string> = { ok: 'bg-emerald-100 text-emerald-700', degraded: 'bg-amber-100 text-amber-700', down: 'bg-red-100 text-red-700', unknown: 'bg-neutral-100 text-neutral-500' }
const icon: Record<Day, string> = { ok: 'bg-emerald-50 text-emerald-600', degraded: 'bg-amber-100 text-amber-600', down: 'bg-red-100 text-red-600', unknown: 'bg-neutral-100 text-neutral-400' }
const glyph: Record<Day, string> = { ok: 'M5 12.5l4.5 4.5L19 7.5', degraded: 'M12 8v5m0 3.5h.01', down: 'M8 8l8 8M16 8l-8 8', unknown: 'M8 12h8' }
// The accent edge and tint follow the state; healthy cards stay white.
const card: Record<Day, string> = {
  ok: 'border-neutral-200 bg-white',
  degraded: 'border-amber-200 bg-amber-50/60',
  down: 'border-red-200 bg-red-50/60',
  unknown: 'border-neutral-200 bg-white',
}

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
          <ul className="mt-8 flex flex-col gap-2">
            {items.map((c) => (
              <li key={c.name} className={`relative overflow-hidden rounded-xl border py-3 pl-5 pr-3.5 shadow-[0_1px_2px_rgba(0,0,0,0.04)] ${card[c.state]}`}>
                <span className={`absolute inset-y-0 left-0 w-1 ${bar[c.state]}`} aria-hidden="true" />
                <div className="flex items-center gap-3">
                  <span className={`grid size-8 shrink-0 place-items-center rounded-lg ${icon[c.state]}`} aria-hidden="true">
                    <svg viewBox="0 0 24 24" className="size-4" fill="none" stroke="currentColor" strokeWidth="2" strokeLinecap="round" strokeLinejoin="round"><path d={glyph[c.state]} /></svg>
                  </span>
                  <div className="min-w-0 flex-1">
                    <div className="truncate text-[15px] font-semibold leading-tight text-neutral-900">{c.name}</div>
                    <div className="mt-0.5 truncate text-xs tabular-nums text-neutral-500">
                      {c.uptime_pct === null ? 'No uptime data yet' : `${c.uptime_pct.toFixed(2)}% uptime · ${c.days.length} days`}
                    </div>
                  </div>
                  <span className={`shrink-0 rounded-md px-2 py-1 text-[10px] font-semibold uppercase tracking-wider ${tag[c.state]}`}>{label[c.state]}</span>
                </div>
                <div className="mt-2.5 flex h-3 gap-[2px]" role="img" aria-label={`${c.name}: last ${c.days.length} days`}>
                  {c.days.map((d) => (
                    <span
                      key={d.date}
                      title={`${dayLabel(d.date)}: ${label[d.status]}`}
                      className={`flex-1 rounded-[2px] ${bar[d.status]} transition-opacity duration-150 [@media(hover:hover)]:hover:opacity-70`}
                    />
                  ))}
                </div>
              </li>
            ))}
          </ul>
        )}

        <footer className="mt-10 flex items-center justify-between text-xs text-neutral-400">
          <span>Powered by stillup</span>
          <span>Days with no data are never counted as uptime.</span>
        </footer>
      </div>
    </div>
  )
}
