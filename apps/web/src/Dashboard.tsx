import { useCallback, useState } from 'react'
import { Link } from 'react-router-dom'
import { api } from './api'
import StateBadge from './StateBadge'
import { ago, describe, usePoll, useChannelCount, useWorkspace, type Monitor, type State } from './monitors'
import { EmptyState, ErrorNote, Loading, PageHeader, btnPrimary } from './ui'
import { AlertTriangle, Activity, Check, ChevronRight, Monitor as MonitorIcon, ArrowRight, type LucideIcon } from 'lucide-react'
import { STATUS_DOT, STATUS_LABEL, STATUS_PILL, usePagedIncidents } from './incident'

export const addLink = btnPrimary

type Group = 'down' | 'attention' | 'up' | 'idle' | 'paused'

// Every State maps to exactly one group, so the type checker flags a state that would otherwise vanish.
const GROUP: Record<State, Group> = {
  down: 'down',
  suspect: 'attention',
  recovering: 'attention',
  degraded: 'attention',
  up: 'up',
  pending: 'idle',
  unknown: 'idle',
  paused: 'paused',
}

const GROUPS: { key: Group; label: string }[] = [
  { key: 'down', label: 'Down' },
  { key: 'attention', label: 'Needs attention' },
  { key: 'up', label: 'Up' },
  { key: 'idle', label: 'No data yet' },
  { key: 'paused', label: 'Paused' },
]

function Stat({ label, value, tone, Icon }: { label: string; value: string; tone?: string; Icon: LucideIcon }) {
  return (
    <div className="flex items-center gap-3 rounded-2xl border border-line bg-white p-3 shadow-card md:gap-4 md:p-4">
      <span className="grid size-8 shrink-0 place-items-center rounded-lg bg-neutral-100 text-neutral-600 md:size-10"><Icon className="size-4 md:size-5" aria-hidden="true" /></span>
      <div className="min-w-0">
        <p className="truncate text-xs text-neutral-500 md:text-sm">{label}</p>
        <p className={`text-xl md:text-2xl font-semibold tracking-tight tabular-nums ${tone ?? 'text-neutral-900'}`}>{value}</p>
      </div>
    </div>
  )
}

function Card({ title, aside, children }: { title: string; aside?: React.ReactNode; children: React.ReactNode }) {
  return (
    <section className="flex flex-col rounded-2xl border border-line bg-white shadow-card">
      <div className="flex items-center gap-3 px-5 pt-5">
        <h2 className="text-lg font-semibold tracking-tight">{title}</h2>
        {aside && <div className="ml-auto text-sm">{aside}</div>}
      </div>
      <div className="mt-3 flex-1">{children}</div>
    </section>
  )
}

function Row({ m, incident }: { m: Monitor; incident?: { id: string } }) {
  const [open, setOpen] = useState(false)
  const lc = m.last_check
  return (
    <li>
      <div className="flex items-center gap-2 px-2 py-1.5 hover:bg-neutral-50 sm:px-3">
        <button
          type="button"
          onClick={() => setOpen(!open)}
          aria-expanded={open}
          aria-label={`${open ? 'Collapse' : 'Expand'} ${m.name}`}
          className="grid size-8 shrink-0 place-items-center rounded-md text-neutral-500 hover:bg-neutral-100"
        >
          <ChevronRight className={`size-4 transition-transform ${open ? 'rotate-90' : ''}`} />
        </button>
        <Link to={`/monitors/${m.id}`} className="min-w-0 flex-1 truncate font-medium hover:underline">{m.name}</Link>
        <StateBadge state={m.state} lastOutcome={lc?.outcome} />
        {incident && <Link to={`/incidents/${incident.id}`} className="shrink-0 text-sm font-medium text-red-700 hover:underline">Incident</Link>}
      </div>
      {open && (
        <dl className="grid grid-cols-2 gap-x-4 gap-y-3 border-t border-line bg-neutral-50/60 px-4 py-3 text-sm sm:grid-cols-4">
          <div className="col-span-2"><dt className="text-xs text-neutral-500">URL</dt><dd className="break-all">{m.method} {m.url}</dd></div>
          <div><dt className="text-xs text-neutral-500">Last check</dt><dd>{lc ? `${describe(lc)} · ${ago(lc.observed_at)}` : 'No checks yet'}</dd></div>
          <div><dt className="text-xs text-neutral-500">Response time</dt><dd className="tabular-nums">{lc && lc.outcome !== 'unknown' ? `${lc.total_ms} ms` : '–'}</dd></div>
          <div><dt className="text-xs text-neutral-500">Interval</dt><dd>every {m.interval_seconds}s</dd></div>
          <div><dt className="text-xs text-neutral-500">Status page</dt><dd>{m.published ? 'Published' : 'Not published'}</dd></div>
          <div className="col-span-2 flex items-end gap-4">
            <Link to={`/monitors/${m.id}`} className="font-medium underline underline-offset-2">Details</Link>
            {incident && <Link to={`/incidents/${incident.id}`} className="font-medium text-red-700 underline underline-offset-2">View incident</Link>}
          </div>
        </dl>
      )}
    </li>
  )
}

export default function Dashboard() {
  const { ws, canEdit } = useWorkspace()
  const channels = useChannelCount()
  const wsId = ws?.id
  const [monitors, setMonitors] = useState<Monitor[] | null>(null)
  const [error, setError] = useState('')

  const load = useCallback(async () => {
    if (!wsId) return
    try {
      setMonitors((await api<Monitor[]>(`/workspaces/${wsId}/monitors`)) ?? [])
      setError('')
    } catch {
      setError('Could not load monitors.')
    }
  }, [wsId])
  usePoll(load)

  // Active = open or acknowledged. The API takes one status per request, so fetch both and merge.
  const open = usePagedIncidents(wsId, 'open')
  const acked = usePagedIncidents(wsId, 'acknowledged')
  const { load: loadOpen } = open
  const { load: loadAcked } = acked
  const loadActive = useCallback(async () => {
    await Promise.all([loadOpen(), loadAcked()])
  }, [loadOpen, loadAcked])
  usePoll(loadActive)
  const activeAll = [...(open.items ?? []), ...(acked.items ?? [])].sort((a, b) => b.started_at.localeCompare(a.started_at))
  const incidentError = open.error || acked.error

  const count = (g: Group) => (monitors ?? []).filter((m) => GROUP[m.state] === g).length
  const grouped = GROUPS.map((g) => ({ ...g, items: (monitors ?? []).filter((m) => GROUP[m.state] === g.key) })).filter((g) => g.items.length > 0)

  const down = count('down')
  const attention = count('attention')
  const known = (monitors ?? []).flatMap((m) => (m.availability_24h?.uptime_pct != null ? [m.availability_24h.uptime_pct] : []))
  const avg = known.length ? known.reduce((t, x) => t + x, 0) / known.length : null
  const banner =
    !monitors || monitors.length === 0
      ? null
      : down > 0
        ? { tone: 'border-red-200 bg-red-50 text-red-800', dot: 'bg-bad', text: `${down} monitor${down === 1 ? ' is' : 's are'} down` }
        : attention > 0
          ? { tone: 'border-amber-200 bg-amber-50 text-amber-800', dot: 'bg-warn', text: `${attention} monitor${attention === 1 ? ' needs' : 's need'} attention` }
          : activeAll.length > 0
            ? { tone: 'border-amber-200 bg-amber-50 text-amber-800', dot: 'bg-warn', text: `${activeAll.length} open incident${activeAll.length === 1 ? '' : 's'}` }
          : count('up') === 0
            ? { tone: 'border-line bg-neutral-50 text-neutral-700', dot: 'bg-neutral-300', text: 'Waiting for the first checks' }
            : { tone: 'border-emerald-200 bg-emerald-50 text-emerald-800', dot: 'bg-ok', text: 'All monitors are up' }

  const steps = [
    { label: 'Add your first monitor', to: '/monitors/new', done: (monitors?.length ?? 0) > 0, show: canEdit },
    { label: 'Add an alert channel so someone hears about outages', to: '/alerts', done: (channels ?? 0) > 0, show: channels !== null },
    { label: 'Publish a monitor to your status page', to: monitors?.[0] ? `/monitors/${monitors[0].id}/edit` : '/monitors/new', done: !!monitors?.some((m) => m.published), show: canEdit },
  ].filter((x) => x.show)
  const todo = !!monitors && monitors.length > 0 && steps.some((x) => !x.done)

  return (
    <div className="space-y-8">
      <PageHeader title="Overview">
        {canEdit && monitors && monitors.length > 0 && <Link to="/monitors/new" className={addLink}>Add monitor</Link>}
      </PageHeader>
      {error && <ErrorNote onRetry={() => void load()}>{error}</ErrorNote>}
      {!monitors && !error && <Loading />}

      {banner && (
        <div role="status" className={`flex items-center gap-2.5 rounded-2xl border px-4 py-3 font-medium ${banner.tone}`}>
          <span aria-hidden="true" className={`size-2.5 rounded-full ${banner.dot}`} />
          {banner.text}
        </div>
      )}

      {monitors && monitors.length > 0 && (
        <section className="grid grid-cols-2 gap-3 md:grid-cols-4">
          <Stat Icon={MonitorIcon} label="Monitors" value={String(monitors.length)} />
          <Stat Icon={Check} label="Operational" value={String(count('up'))} tone="text-emerald-600" />
          <Stat Icon={AlertTriangle} label="Affected" value={String(down + attention)} tone={down + attention ? 'text-red-600' : ''} />
          <Stat Icon={Activity} label="Avg uptime (24h)" value={avg === null ? '—' : `${avg.toFixed(2)}%`} />
        </section>
      )}

      {monitors?.length === 0 && !canEdit && <EmptyState title="No monitors yet">Ask an owner, admin or editor to add one.</EmptyState>}

      {todo && (
        <section aria-label="Getting started" className="rounded-2xl border border-line bg-white shadow-card p-4">
          <h2 className="font-medium">Get set up</h2>
          <p className="mt-0.5 text-sm text-neutral-500">Add a URL and stillup checks it for you, opens an incident if it goes down, and alerts your team.</p>
          <ol className="mt-3 space-y-1">
            {steps.map((x) => (
              <li key={x.label}>
                <Link to={x.to} className="flex items-center gap-3 rounded-lg px-2 py-2 text-sm hover:bg-neutral-50">
                  <span aria-hidden="true" className={`grid size-5 shrink-0 place-items-center rounded-full border ${x.done ? 'border-ok bg-ok text-white' : 'border-neutral-300'}`}>
                    {x.done && <Check className="size-3" />}
                  </span>
                  <span className={x.done ? 'text-neutral-500 line-through' : 'font-medium'}>{x.label}</span>
                  <span className="sr-only">{x.done ? ' (done)' : ' (to do)'}</span>
                </Link>
              </li>
            ))}
          </ol>
        </section>
      )}

      <div className="grid items-start gap-5 lg:grid-cols-2">
        {(activeAll.length > 0 || incidentError) && (
          <Card title="Active incidents" aside={<Link to="/incidents" className="inline-flex items-center gap-1 text-neutral-500 hover:text-neutral-900">View all <ArrowRight className="size-3.5" aria-hidden="true" /></Link>}>
            {incidentError && <div className="px-5 pb-3"><ErrorNote>{incidentError}</ErrorNote></div>}
            <ol className="mx-5 mb-5 space-y-5 border-l border-line pl-6">
              {activeAll.slice(0, 5).map((i) => (
                <li key={i.id} className="relative">
                  <span aria-hidden="true" className={`absolute -left-[31px] top-1 size-2.5 rounded-full ring-4 ring-white ${STATUS_DOT[i.status]}`} />
                  <p className="text-sm text-neutral-500">{new Date(i.started_at).toLocaleDateString(undefined, { month: 'short', day: 'numeric', year: 'numeric' })}</p>
                  <Link to={`/incidents/${i.id}`} className="mt-2 block rounded-xl border border-line p-3 text-sm hover:bg-neutral-50">
                    <div className="flex flex-wrap items-center gap-x-3 gap-y-1">
                      <span className="font-semibold">{monitors?.find((m) => m.id === i.monitor_id)?.name ?? 'Unknown monitor'} <span className="font-normal capitalize text-neutral-500">· {i.condition}</span></span>
                      <span className={`rounded-full px-2.5 py-0.5 text-xs font-medium ${STATUS_PILL[i.status]}`}>{STATUS_LABEL[i.status]}</span>
                    </div>
                    <p className="mt-1 text-neutral-600">Started {ago(i.started_at)}. Severity: {i.severity}.</p>
                  </Link>
                </li>
              ))}
            </ol>
          </Card>
        )}

        {grouped.length > 0 && (
          <Card title="System health" aside={<span className="text-neutral-500">{monitors?.length ?? 0} monitors</span>}>
            <div className="space-y-5 px-1 pb-3">
              {grouped.map((g) => (
                <div key={g.key}>
                  <p className="px-4 pt-2 text-xs font-medium uppercase tracking-wide text-neutral-500">{g.label} · {count(g.key)}</p>
                  <ul className="mt-1 divide-y divide-line">
                    {g.items.map((m) => (
                      <Row key={m.id} m={m} incident={activeAll.find((i) => i.monitor_id === m.id)} />
                    ))}
                  </ul>
                </div>
              ))}
            </div>
          </Card>
        )}
      </div>

      {monitors?.length === 0 && canEdit && (
        <EmptyState title="No monitors yet" action={<Link to="/monitors/new" className={addLink}>Add monitor</Link>}>
          Add a URL and stillup checks it for you, then opens an incident if it goes down.
        </EmptyState>
      )}
    </div>
  )
}
