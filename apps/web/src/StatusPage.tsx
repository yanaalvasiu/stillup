import { useEffect, useState } from 'react'
import { useParams } from 'react-router-dom'
import { api } from './api'

export type Day = 'ok' | 'degraded' | 'down' | 'unknown'
export type Component = { name: string; state: Day; uptime_pct: number | null; days: { date: string; status: Day }[] }

const tone: Record<Day, string> = {
  ok: 'bg-ok',
  degraded: 'bg-warn',
  down: 'bg-bad',
  unknown: 'bg-neutral-200',
}
const label: Record<Day, string> = { ok: 'Operational', degraded: 'Degraded', down: 'Outage', unknown: 'No data' }

type Overall = { dot: string; headline: string; note: string }

function overall(groups: Component[]): Overall {
  if (groups.length === 0) {
    return { dot: 'bg-neutral-300', headline: 'No components published yet', note: 'This page shows live status once monitors are published to it.' }
  }
  const today = groups.map((g) => g.state) // current state; today's bar is history
  if (today.includes('down')) return { dot: 'bg-bad', headline: 'Some systems are down', note: 'We are investigating.' }
  if (today.includes('degraded')) return { dot: 'bg-warn', headline: 'Some systems are degraded', note: 'We are looking into it.' }
  if (today.every((d) => d === 'unknown')) return { dot: 'bg-neutral-300', headline: 'Status unknown', note: 'No recent data.' }
  return { dot: 'bg-ok', headline: 'All systems operational', note: 'Everything is running normally.' }
}

/** Dates are UTC days from the API; format them as UTC so a viewer's timezone cannot shift the label. */
function dayLabel(date: string) {
  return new Date(`${date}T00:00:00Z`).toLocaleDateString('en', { month: 'short', day: 'numeric', timeZone: 'UTC' })
}

export default function StatusPage() {
  const { workspace } = useParams()
  const [groups, setGroups] = useState<Component[] | null>(null)
  const [error, setError] = useState(false)

  useEffect(() => {
    const load = () =>
      api<{ components: Component[] }>(`/status/${workspace}`)
        .then((d) => { setGroups(d!.components); setError(false) })
        .catch((e) => { if (e?.status === 404) { setGroups([]); setError(false) } else setError(true) })
    void load()
    const id = setInterval(() => { if (document.visibilityState === 'visible') void load() }, 60000)
    return () => clearInterval(id)
  }, [workspace])

  if (groups === null && !error) return <p role="status" className="p-12 text-center text-sm text-neutral-500">Loading…</p>
  const list = groups ?? []
  const status = error && groups === null ? { dot: 'bg-neutral-300', headline: 'Status unavailable', note: 'Could not load the status. Try again shortly.' } : overall(list)

  return (
    <div className="mx-auto flex min-h-screen max-w-3xl flex-col px-5 pt-12">
      <header className="flex items-center justify-between">
        <h1 className="flex items-center gap-2.5 text-lg font-semibold tracking-tight">
          <img src="/logo.png" alt="" className="size-7" />
          stillup status
        </h1>
      </header>

      <section className="mt-14" aria-live="polite">
        <div className="flex items-center gap-3">
          <span className={`size-3 rounded-full ${status.dot}`} aria-hidden="true" />
          <h2 className="text-3xl font-semibold tracking-tight">{status.headline}</h2>
        </div>
        <p className="mt-2 pl-6 text-neutral-500">{status.note}</p>
      </section>

      {list.length > 0 && (
        <section className="mt-14">
          <h2 className="text-xs font-medium uppercase tracking-wider text-neutral-500">Last 90 days</h2>
          <ul className="mt-4 divide-y divide-neutral-200 border-y border-neutral-200">
            {list.map((g) => (
              <li key={g.name} className="py-5">
                <div className="flex items-baseline gap-3">
                  <span className="font-medium">{g.name}</span>
                  <span className="text-sm text-neutral-500">{label[g.state]}</span>
                  <span className="ml-auto font-mono text-sm tabular-nums">{g.uptime_pct === null ? 'N/A' : `${g.uptime_pct.toFixed(2)}%`}</span>
                </div>
                <div className="mt-3 flex h-8 items-end gap-[3px]" role="img" aria-label={`${g.name}: last ${g.days.length} days`}>
                  {g.days.map((d) => (
                    <span
                      key={d.date}
                      title={`${dayLabel(d.date)}: ${label[d.status]}`}
                      className={`flex-1 rounded-full ${tone[d.status]} ${d.status === 'ok' ? 'h-5' : 'h-8'}`}
                    />
                  ))}
                </div>
              </li>
            ))}
          </ul>
        </section>
      )}

      <footer className="mt-auto flex items-center justify-between pb-8 pt-24 text-xs text-neutral-500">
        <span>Powered by stillup</span>
        <span>Periods with no data are shown as unknown, never as uptime.</span>
      </footer>
    </div>
  )
}
