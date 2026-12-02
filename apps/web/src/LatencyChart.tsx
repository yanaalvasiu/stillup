import { useState } from 'react'
import { describe, type Check } from './monitors'

const W = 640
const H = 200
const PAD = { l: 64, r: 12, t: 14, b: 24 }

/** Rounds up to 1, 2 or 5 x 10^n so axis ticks read cleanly. */
function niceMax(v: number) {
  const p = 10 ** Math.floor(Math.log10(Math.max(v, 1)))
  return ([1, 2, 5, 10].find((m) => m * p >= v) ?? 10) * p
}

const clock = (t: number) => new Date(t).toLocaleTimeString([], { hour: '2-digit', minute: '2-digit' })

/**
 * Response time over time. Latency is drawn only for checks that got a response, and the line
 * breaks at gaps (> 2x interval), failures and checks that could not run: nothing is interpolated.
 * Failures are red markers, unrunnable checks are grey ticks on the baseline.
 * The checks table below the chart is the accessible, exact view of the same data.
 */
export default function LatencyChart({ checks, intervalSeconds }: { checks: Check[]; intervalSeconds: number }) {
  const [hover, setHover] = useState<number | null>(null)
  const pts = [...checks].sort((a, b) => +new Date(a.observed_at) - +new Date(b.observed_at)).map((c) => ({ c, t: +new Date(c.observed_at) }))
  if (pts.length === 0) return <p className="text-sm text-neutral-500">No checks yet.</p>

  const t0 = pts[0].t
  const t1 = Math.max(pts[pts.length - 1].t, t0 + 1)
  // Scale to successful checks so one 5 s failure cannot flatten the normal range; slower failures sit on the top edge (exact value in the tooltip).
  const hasLatency = pts.some((p) => p.c.outcome !== 'unknown')
  const ups = pts.filter((p) => p.c.outcome === 'up')
  const max = niceMax(Math.max(...(ups.length ? ups : pts).map((p) => (p.c.outcome === 'unknown' ? 0 : p.c.total_ms)), 1) * 1.1)
  const x = (t: number) => PAD.l + ((t - t0) / (t1 - t0)) * (W - PAD.l - PAD.r)
  const y = (ms: number) => PAD.t + (1 - Math.min(ms, max) / max) * (H - PAD.t - PAD.b)
  const px = (p: (typeof pts)[number]) => (pts.length === 1 ? (PAD.l + W - PAD.r) / 2 : x(p.t))
  const gap = 2 * intervalSeconds * 1000

  // Consecutive successful checks with no gap form one segment.
  const segments: string[] = []
  let cur: string[] = []
  pts.forEach((p, i) => {
    const ok = p.c.outcome === 'up'
    const joined = i > 0 && p.t - pts[i - 1].t <= gap && pts[i - 1].c.outcome === 'up'
    if (!ok || !joined) {
      if (cur.length > 1) segments.push(cur.join(' '))
      cur = []
    }
    if (ok) cur.push(`${px(p).toFixed(1)},${y(p.c.total_ms).toFixed(1)}`)
  })
  if (cur.length > 1) segments.push(cur.join(' '))

  const near = (e: React.PointerEvent<SVGSVGElement>) => {
    const r = e.currentTarget.getBoundingClientRect()
    const mx = ((e.clientX - r.left) / r.width) * W
    let best = 0
    pts.forEach((p, i) => {
      if (Math.abs(px(p) - mx) < Math.abs(px(pts[best]) - mx)) best = i
    })
    setHover(best)
  }

  const h = hover === null ? null : pts[hover]
  const downs = pts.filter((p) => p.c.outcome === 'down').length
  const unknowns = pts.filter((p) => p.c.outcome === 'unknown').length

  return (
    <figure className="relative">
      <svg
        viewBox={`0 0 ${W} ${H}`}
        className="w-full touch-pan-y"
        role="img"
        aria-label={`Response time for the last ${pts.length} checks, ${downs} failed, ${unknowns} could not run. Exact values are in the table below.`}
        onPointerMove={near}
        onPointerLeave={() => setHover(null)}
      >
        {(hasLatency ? [0, 0.5, 1] : [0]).map((f) => (
          <g key={f}>
            <line x1={PAD.l} x2={W - PAD.r} y1={y(max * f)} y2={y(max * f)} className="stroke-neutral-200" strokeWidth={1} />
            {hasLatency && <text x={PAD.l - 6} y={y(max * f) + 4} textAnchor="end" className="fill-neutral-500 text-[11px]">{Math.round(max * f).toLocaleString()} ms</text>}
          </g>
        ))}
        <text x={PAD.l} y={H - 6} className="fill-neutral-500 text-[11px]">{clock(t0)}</text>
        <text x={W - PAD.r} y={H - 6} textAnchor="end" className="fill-neutral-500 text-[11px]">{clock(t1)}</text>

        {segments.map((s) => (
          <polyline key={s} points={s} fill="none" className="stroke-blue-600" strokeWidth={2} strokeLinecap="round" strokeLinejoin="round" />
        ))}
        {pts.map((p) => {
          if (p.c.outcome === 'unknown') return <rect key={p.c.id} x={px(p) - 1} y={H - PAD.b - 6} width={2} height={6} className="fill-neutral-400" />
          const bad = p.c.outcome === 'down'
          return <circle key={p.c.id} cx={px(p)} cy={y(p.c.total_ms)} r={bad ? 4 : 2.5} className={bad ? 'fill-bad stroke-white' : 'fill-blue-600 stroke-white'} strokeWidth={bad ? 2 : 1} />
        })}
        {h && <line x1={px(h)} x2={px(h)} y1={PAD.t} y2={H - PAD.b} className="stroke-neutral-400" strokeWidth={1} />}
      </svg>
      {h && (
        <figcaption
          className="pointer-events-none absolute top-0 -translate-x-1/2 rounded-md border border-neutral-200 bg-white px-2.5 py-1.5 text-xs shadow-sm"
          style={{ left: `${Math.min(88, Math.max(12, (px(h) / W) * 100))}%` }}
        >
          <span className="block text-neutral-500">{new Date(h.t).toLocaleString()}</span>
          <span className="block font-medium">{describe(h.c)}{h.c.outcome !== 'unknown' && ` · ${h.c.total_ms} ms`}</span>
        </figcaption>
      )}
      <p className="mt-1 text-xs text-neutral-500">
        <span className="mr-3"><span aria-hidden="true" className="mr-1 inline-block h-0.5 w-3 bg-blue-600 align-middle" />Response time</span>
        <span className="mr-3"><span aria-hidden="true" className="mr-1 inline-block size-2 rounded-full bg-bad align-middle" />Failed check</span>
        <span><span aria-hidden="true" className="mr-1 inline-block h-1.5 w-0.5 bg-neutral-400 align-middle" />Could not run</span>
      </p>
    </figure>
  )
}
