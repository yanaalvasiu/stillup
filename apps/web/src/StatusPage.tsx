import { groups, type Day } from './sample'

const bar: Record<Day, string> = {
  ok: 'bg-ok',
  degraded: 'bg-warn',
  down: 'bg-bad',
  unknown: 'bg-neutral-200',
}
const label: Record<Day, string> = {
  ok: 'Operational',
  degraded: 'Degraded',
  down: 'Outage',
  unknown: 'No data',
}

function Check({ className = 'text-ok' }: { className?: string }) {
  return (
    <svg viewBox="0 0 20 20" className={`size-4 shrink-0 ${className}`} aria-hidden="true">
      <circle cx="10" cy="10" r="10" fill="currentColor" />
      <path d="m6 10.3 2.8 2.8L14 7.8" fill="none" stroke="#fff" strokeWidth="2" strokeLinecap="round" strokeLinejoin="round" />
    </svg>
  )
}

function dayLabel(i: number, n: number) {
  const d = new Date(Date.UTC(2026, 11, 2) - (n - 1 - i) * 864e5)
  return d.toLocaleDateString('en', { month: 'short', day: 'numeric', timeZone: 'UTC' })
}

export default function StatusPage() {
  return (
    <div className="mx-auto flex min-h-screen max-w-[700px] flex-col px-4 pt-10">
      <header className="flex items-center justify-between">
        <h1 className="flex items-center gap-2 text-2xl font-semibold tracking-tight">
          <img src="/logo.png" alt="" className="size-8" />
          stillup
        </h1>
        <button className="rounded-lg bg-neutral-900 px-4 py-2 text-sm font-medium text-white hover:bg-neutral-700 focus-visible:outline-2 focus-visible:outline-offset-2">
          Subscribe to updates
        </button>
      </header>

      <section className="mt-8 overflow-hidden rounded-xl border border-ok/60" aria-live="polite">
        <div className="flex items-center gap-2 bg-ok/15 px-4 py-3.5">
          <Check />
          <h2 className="font-medium">We’re fully operational</h2>
        </div>
        <p className="px-4 py-4 text-sm text-neutral-700">We’re not aware of any issues affecting our systems.</p>
      </section>

      <section className="mt-6 rounded-xl border border-neutral-200 shadow-sm">
        <div className="flex items-center gap-3 px-4 py-4">
          <h2 className="font-medium">System status</h2>
          <span className="text-sm text-neutral-500">Last 90 days</span>
        </div>
        <ul>
          {groups.map((g) => (
            <li key={g.name} className="border-t border-neutral-100 px-4 py-4">
              <div className="flex items-center gap-2 text-sm">
                <Check className={g.uptime === null ? 'text-neutral-300' : 'text-ok'} />
                <span className="font-medium">{g.name}</span>
                <span className="text-neutral-500">
                  {g.components} component{g.components === 1 ? '' : 's'}
                </span>
                <span className="ml-auto text-neutral-500">{g.uptime === null ? 'N/A' : `${g.uptime}% uptime`}</span>
              </div>
              <div className="mt-2.5 flex h-6 gap-px" role="img" aria-label={`${g.name}: last 90 days`}>
                {g.days.map((d, i) => (
                  <span
                    key={i}
                    title={`${dayLabel(i, g.days.length)}: ${label[d]}`}
                    className={`flex-1 rounded-[1.5px] ${bar[d]}`}
                  />
                ))}
              </div>
            </li>
          ))}
        </ul>
      </section>

      <div className="mt-6 text-center">
        <button className="rounded-lg border border-neutral-300 px-4 py-2 text-sm font-medium hover:bg-neutral-50">
          View history
        </button>
      </div>

      <footer className="mt-auto pb-8 pt-20 text-center text-xs text-neutral-500">
        <p className="text-sm">Powered by stillup</p>
        <p className="mx-auto mt-3 max-w-md leading-relaxed">
          Availability is calculated from known monitoring time only. Periods with no data are shown as unknown and
          are not counted as uptime.
        </p>
      </footer>
    </div>
  )
}
