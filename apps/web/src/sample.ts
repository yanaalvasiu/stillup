// Sample data until the public status API exists (Phase C).
export type Day = 'ok' | 'degraded' | 'down' | 'unknown'
export type Group = { name: string; components: number; uptime: number | null; days: Day[] }

const DAYS = 90

// Deterministic so the page renders the same on every load.
function history(seed: number, badRate: number): Day[] {
  let s = seed
  const rand = () => ((s = (s * 1664525 + 1013904223) % 4294967296) / 4294967296)
  return Array.from({ length: DAYS }, () => {
    const r = rand()
    return r < badRate / 4 ? 'down' : r < badRate ? 'degraded' : 'ok'
  })
}

export const groups: Group[] = [
  { name: 'API', components: 6, uptime: 99.97, days: history(1, 0.12) },
  { name: 'Dashboard', components: 4, uptime: 99.82, days: history(2, 0.2) },
  { name: 'Notifications', components: 3, uptime: 99.94, days: history(3, 0.1) },
  { name: 'Probes', components: 1, uptime: 100, days: history(4, 0.04) },
  { name: 'Webhooks', components: 2, uptime: null, days: Array(DAYS).fill('unknown') },
]
