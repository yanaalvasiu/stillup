export type Day = 'ok' | 'degraded' | 'down' | 'unknown'
export type Group = { name: string; components: number; uptime: number | null; days: Day[] }

const tone: Record<Day, string> = {
  ok: 'bg-ok',
  degraded: 'bg-warn',
  down: 'bg-bad',
  unknown: 'bg-neutral-200',
}
const label: Record<Day, string> = { ok: 'Operational', degraded: 'Degraded', down: 'Outage', unknown: 'No data' }

type Overall = { dot: string; headline: string; note: string }

function overall(groups: Group[]): Overall {
  if (groups.length === 0) {
    return { dot: 'bg-neutral-300', headline: 'No components published yet', note: 'This page shows live status once monitors are published to it.' }
  }
  const today = groups.map((g) => g.days.at(-1) ?? 'unknown')
  if (today.includes('down')) return { dot: 'bg-bad', headline: 'Some systems are down', note: 'We are investigating.' }
  if (today.includes('degraded')) return { dot: 'bg-warn', headline: 'Some systems are degraded', note: 'We are looking into it.' }
  if (today.every((d) => d === 'unknown')) return { dot: 'bg-neutral-300', headline: 'Status unknown', note: 'No recent data.' }
  return { dot: 'bg-ok', headline: 'All systems operational', note: 'Everything is running normally.' }
}

function dayLabel(i: number, n: number) {
  const d = new Date(Date.now() - (n - 1 - i) * 864e5)
  return d.toLocaleDateString('en', { month: 'short', day: 'numeric' })
}

// shortcut: no public status API yet, so there is nothing to show; wire this to it in #12.
export default function StatusPage({ groups = [] }: { groups?: Group[] }) {
  const status = overall(groups)

  return (
    <div className="mx-auto flex min-h-screen max-w-3xl flex-col px-5 pt-12">
      <header className="flex items-center justify-between">
        <h1 className="flex items-center gap-2.5 text-lg font-semibold tracking-tight">
          <img src="/logo.png" alt="" className="size-7" />
          stillup status
        </h1>
        <button className="text-sm text-neutral-600 underline-offset-4 hover:text-neutral-900 hover:underline">Subscribe to updates</button>
      </header>

      <section className="mt-14" aria-live="polite">
        <div className="flex items-center gap-3">
          <span className={`size-3 rounded-full ${status.dot}`} aria-hidden="true" />
          <h2 className="text-3xl font-semibold tracking-tight">{status.headline}</h2>
        </div>
        <p className="mt-2 pl-6 text-neutral-500">{status.note}</p>
      </section>

      {groups.length > 0 && (
        <section className="mt-14">
          <h2 className="text-xs font-medium uppercase tracking-wider text-neutral-500">Last 90 days</h2>
          <ul className="mt-4 divide-y divide-neutral-200 border-y border-neutral-200">
            {groups.map((g) => (
              <li key={g.name} className="py-5">
                <div className="flex items-baseline gap-3">
                  <span className="font-medium">{g.name}</span>
                  <span className="text-sm text-neutral-500">
                    {g.components} component{g.components === 1 ? '' : 's'}
                  </span>
                  <span className="ml-auto font-mono text-sm tabular-nums">{g.uptime === null ? 'N/A' : `${g.uptime.toFixed(2)}%`}</span>
                </div>
                <div className="mt-3 flex h-8 items-end gap-[3px]" role="img" aria-label={`${g.name}: last ${g.days.length} days`}>
                  {g.days.map((d, i) => (
                    <span
                      key={i}
                      title={`${dayLabel(i, g.days.length)}: ${label[d]}`}
                      className={`flex-1 rounded-full ${tone[d]} ${d === 'ok' ? 'h-5' : 'h-8'}`}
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
