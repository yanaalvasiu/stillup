import { describe, expect, it } from 'vitest'
import { resolveNeedsConfirm } from './incident'

describe('resolveNeedsConfirm', () => {
  it('asks only when the monitor is still down', () => {
    expect(resolveNeedsConfirm('down')).toBe(true)
  })

  it('does not ask for any other monitor state', () => {
    for (const state of ['up', 'suspect', 'recovering', 'degraded', 'pending', 'paused', 'unknown']) {
      expect(resolveNeedsConfirm(state)).toBe(false)
    }
    expect(resolveNeedsConfirm(undefined)).toBe(false)
  })
})
