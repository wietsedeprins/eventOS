import { describe, expect, it } from 'vitest'
import { formatMoney, formatRange, fromLocalInput, initials, toLocalInput } from '../src/format'

describe('event timezone conversion', () => {
  it('interprets input in the event timezone, not the browser timezone', () => {
    // Summer: Brussels is UTC+2
    expect(fromLocalInput('2027-07-09T14:00', 'Europe/Brussels')).toBe('2027-07-09T12:00:00Z')
    // Winter: Brussels is UTC+1
    expect(fromLocalInput('2027-12-18T19:00', 'Europe/Brussels')).toBe('2027-12-18T18:00:00Z')
    expect(fromLocalInput('2027-07-09T14:00', 'America/New_York')).toBe('2027-07-09T18:00:00Z')
  })

  it('round-trips through the input format', () => {
    for (const iso of ['2027-07-09T12:00:00Z', '2027-03-28T00:30:00Z', '2027-10-31T01:30:00Z']) {
      expect(fromLocalInput(toLocalInput(iso, 'Europe/Brussels'), 'Europe/Brussels')).toBe(iso)
    }
  })

  it('handles the daylight-saving switch', () => {
    // 28 March 2027 03:00 local is the first valid time after the switch (UTC+2)
    expect(fromLocalInput('2027-03-28T03:00', 'Europe/Brussels')).toBe('2027-03-28T01:00:00Z')
    expect(toLocalInput('2027-03-28T00:59:00Z', 'Europe/Brussels')).toBe('2027-03-28T01:59')
  })

  it('returns an empty value for missing dates and rejects garbage', () => {
    expect(toLocalInput(null, 'Europe/Brussels')).toBe('')
    expect(() => fromLocalInput('morgen', 'Europe/Brussels')).toThrow()
  })
})

describe('formatting', () => {
  it('formats ranges on one day compactly', () => {
    const same = formatRange('2027-12-18T18:00:00Z', '2027-12-18T22:00:00Z', 'Europe/Brussels')
    expect(same).toMatch(/19:00 – 23:00$/)
  })

  it('formats money in minor units', () => {
    expect(formatMoney(14900, 'EUR').replace(/\s/g, ' ')).toBe('€ 149,00')
  })

  it('builds initials', () => {
    expect(initials('Sara Peeters')).toBe('SP')
    expect(initials('  lotte ')).toBe('L')
  })
})
