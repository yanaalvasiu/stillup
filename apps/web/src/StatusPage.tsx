import { useEffect, useState } from 'react'
import { useParams } from 'react-router-dom'
import { api } from './api'

export type Day = 'ok' | 'degraded' | 'down' | 'unknown'
export type Component = { name: string; state: Day; uptime_pct: number | null; days: { date: string; status: Day }[] }
export type Incident = { title: string; status: 'investigating' | 'acknowledged'; started_at: string }

const label: Record<Day, string> = { ok: 'Operational', degraded: 'Degraded', down: 'Outage', unknown: 'No data' }
const bar: Record<Day, string> = { ok: 'bg-ok', degraded: 'bg-warn', down: 'bg-bad', unknown: 'bg-neutral-200' }
const text: Record<Day, string> = { ok: 'text-emerald-600', degraded: 'text-amber-600', down: 'text-red-500', unknown: 'text-neutral-400' }

type Overall = { dot: string; headline: string; note: string }

function overall(list: Component[]): Overall {
  const n = list.length
  const bad = list.filter((c) => c.state === 'down').length
  const slow = list.filter((c) => c.state === 'degraded').length
  if (n === 0) return { dot: 'bg-neutral-300', headline: 'Nothing published yet', note: 'Status shows here once monitors are published to this page.' }
  if (bad === n) return { dot: 'bg-bad', headline: 'Major outage', note: `All ${n} service${n === 1 ? ' is' : 's are'} down.` }
  if (bad > 0) return { dot: 'bg-bad', headline: 'Partial system outage', note: `${bad + slow} of ${n} services are affected.` }
  if (slow > 0) return { dot: 'bg-warn', headline: 'Degraded performance', note: `${slow} of ${n} service${n === 1 ? ' is' : 's are'} affected.` }
  if (list.every((c) => c.state === 'unknown')) return { dot: 'bg-neutral-300', headline: 'Status unknown', note: 'No recent data.' }
  return { dot: 'bg-ok', headline: 'All systems operational', note: `All ${n} service${n === 1 ? ' is' : 's are'} running normally.` }
}

/** Dates are UTC days from the API; format them as UTC so a viewer's timezone cannot shift the label. */
function dayLabel(date: string) {
  return new Date(`${date}T00:00:00Z`).toLocaleDateString('en', { month: 'short', day: 'numeric', timeZone: 'UTC' })
}

export default function StatusPage() {
  const { workspace } = useParams()
  const [data, setData] = useState<{ components: Component[]; incidents: Incident[] } | null>(null)
  const [error, setError] = useState(false)

  useEffect(() => {
    const load = () =>
      api<{ components: Component[]; incidents: Incident[] }>(`/status/${workspace}`)
        .then((d) => { setData(d!); setError(false) })
        .catch((e) => { if (e?.status === 404) { setData({ components: [], incidents: [] }); setError(false) } else setError(true) })
    void load()
    const id = setInterval(() => { if (document.visibilityState === 'visible') void load() }, 60000)
    return () => clearInterval(id)
  }, [workspace])

  if (data === null && !error) return <p role="status" className="p-12 text-center text-sm text-neutral-500">Loading…</p>
  const items = data?.components ?? []
  const incidents = data?.incidents ?? []
  const status = data === null ? { dot: 'bg-neutral-300', headline: 'Status unavailable', note: 'Could not load the status. Try again shortly.' } : overall(items)

  return (
    <div className="min-h-screen bg-[#FAFAFA] px-4 py-10">
      <div className="mx-auto max-w-[760px] rounded-[10px] border border-[#E5E7EB] bg-white px-5 pb-5">
        <header className="flex items-center border-b border-[#E5E7EB] py-4">
          <h1 className="flex items-center gap-2 text-[15px] font-semibold tracking-tight text-neutral-900">
            <img src="/logo.png" alt="" className="size-6" />
            stillup status
          </h1>
        </header>

        <section aria-live="polite" className="pt-6">
          <div className="flex items-center gap-2.5">
            <span className={`size-2.5 shrink-0 rounded-full ${status.dot}`} aria-hidden="true" />
            <h2 className="text-[24px] font-semibold leading-tight tracking-tight text-neutral-900">{status.headline}</h2>
          </div>
          <p className="mt-1.5 text-sm text-neutral-500">{status.note}</p>
          {data && <p className="text-sm text-neutral-500">Last checked just now</p>}
        </section>

        {items.length > 0 && (
          <section className="mt-8">
            <div className="flex items-baseline justify-between">
              <h2 className="text-[15px] font-semibold text-neutral-900">Service status</h2>
              <span className="text-sm text-neutral-500">Last 90 days</span>
            </div>
            <ul className="mt-3 divide-y divide-[#E5E7EB] rounded-[10px] border border-[#E5E7EB] px-5">
              {items.map((c) => (
                <li key={c.name} className="py-5">
                  <div className="flex items-baseline justify-between gap-3">
                    <span className="min-w-0 truncate text-sm font-medium text-neutral-900">{c.name}</span>
                    <span className={`shrink-0 text-xs font-normal ${text[c.state]}`}>{label[c.state]}</span>
                  </div>
                  <div className="mt-3 flex h-[26px] gap-[2px]" role="img" aria-label={`${c.name}: last ${c.days.length} days`}>
                    {c.days.map((d) => (
                      <span
                        key={d.date}
                        title={`${dayLabel(d.date)}: ${label[d.status]}`}
                        className={`flex-1 rounded-[2px] ${bar[d.status]} transition-opacity duration-150 [@media(hover:hover)]:hover:opacity-70`}
                      />
                    ))}
                  </div>
                  <div className="mt-2 flex justify-between text-xs text-neutral-500">
                    <span>{c.days.length} days ago</span>
                    <span className="tabular-nums">{c.uptime_pct === null ? 'No uptime data' : `${c.uptime_pct.toFixed(2)}% uptime`}</span>
                    <span>Today</span>
                  </div>
                </li>
              ))}
            </ul>
            <ul className="mt-4 flex flex-wrap justify-center gap-x-4 gap-y-1 text-xs text-neutral-500" aria-label="Legend">
              {(['ok', 'degraded', 'down', 'unknown'] as const).map((s) => (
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
                    Started {new Date(i.started_at).toLocaleString('en', { month: 'short', day: 'numeric', hour: 'numeric', minute: '2-digit', timeZone: 'UTC', timeZoneName: 'short' })}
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
