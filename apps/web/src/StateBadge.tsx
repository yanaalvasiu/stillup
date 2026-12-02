import type { State } from './monitors'

const STATE: Record<State, { label: string; dot: string }> = {
  up: { label: 'Up', dot: 'bg-ok' },
  down: { label: 'Down', dot: 'bg-bad' },
  suspect: { label: 'Checking', dot: 'bg-warn' },
  recovering: { label: 'Recovering', dot: 'bg-warn' },
  degraded: { label: 'Degraded', dot: 'bg-warn' },
  pending: { label: 'Waiting for first check', dot: 'bg-neutral-300' },
  paused: { label: 'Paused', dot: 'bg-neutral-400' },
  unknown: { label: 'No recent data', dot: 'bg-neutral-300' },
}

/** `pending` with only unrunnable checks (e.g. a blocked address) is "Cannot check", not "Waiting". */
export default function StateBadge({ state, lastOutcome }: { state: State; lastOutcome?: string }) {
  const s = STATE[state]
  const label = state === 'pending' && lastOutcome === 'unknown' ? 'Cannot check' : s.label
  return (
    <span className="inline-flex items-center gap-1.5 text-sm">
      <span aria-hidden="true" className={`size-2 rounded-full ${s.dot}`} />
      {label}
    </span>
  )
}
