/**
 * Formatting helpers. Event times are always shown and edited in the EVENT's
 * timezone (not the browser's): a festival in Gent starts at 14:00 Brussels time,
 * wherever the organizer is.
 */

export const DEFAULT_LOCALE = 'nl-BE'

/** Offset (ms) of `timeZone` from UTC at the given instant. */
export function timeZoneOffset(instant: Date, timeZone: string): number {
  const parts = new Intl.DateTimeFormat('en-US', {
    timeZone,
    hourCycle: 'h23',
    year: 'numeric',
    month: '2-digit',
    day: '2-digit',
    hour: '2-digit',
    minute: '2-digit',
    second: '2-digit',
  }).formatToParts(instant)
  const get = (type: string) => Number(parts.find((p) => p.type === type)?.value)
  const asUtc = Date.UTC(get('year'), get('month') - 1, get('day'), get('hour'), get('minute'), get('second'))
  return asUtc - Math.floor(instant.getTime() / 1000) * 1000
}

/** ISO instant → value for <input type="datetime-local"> in the given timezone ("2027-07-09T14:00"). */
export function toLocalInput(iso: string | null | undefined, timeZone: string): string {
  if (!iso) return ''
  const date = new Date(iso)
  const local = new Date(date.getTime() + timeZoneOffset(date, timeZone))
  return local.toISOString().slice(0, 16)
}

/** Value of <input type="datetime-local"> interpreted in `timeZone` → UTC ISO string. */
export function fromLocalInput(value: string, timeZone: string): string {
  const match = /^(\d{4})-(\d{2})-(\d{2})T(\d{2}):(\d{2})/.exec(value)
  if (!match) throw new Error(`Invalid local date-time: ${value}`)
  const [, y, mo, d, h, mi] = match.map(Number) as [number, number, number, number, number, number]
  const wallClock = Date.UTC(y, mo - 1, d, h, mi)
  // Two passes handle the offset change around daylight-saving transitions.
  let utc = wallClock - timeZoneOffset(new Date(wallClock), timeZone)
  utc = wallClock - timeZoneOffset(new Date(utc), timeZone)
  return new Date(utc).toISOString().replace('.000Z', 'Z')
}

export function formatDate(iso: string | null | undefined, timeZone?: string, locale = DEFAULT_LOCALE): string {
  if (!iso) return '—'
  return new Intl.DateTimeFormat(locale, { dateStyle: 'medium', timeZone }).format(new Date(iso))
}

export function formatDateTime(iso: string | null | undefined, timeZone?: string, locale = DEFAULT_LOCALE): string {
  if (!iso) return '—'
  return new Intl.DateTimeFormat(locale, { dateStyle: 'medium', timeStyle: 'short', timeZone }).format(new Date(iso))
}

/** "9 jul 2027, 14:00 – 11 jul 2027, 23:59" or "18 dec 2027, 19:00 – 23:00" on one day. */
export function formatRange(startIso: string, endIso: string, timeZone?: string, locale = DEFAULT_LOCALE): string {
  const start = new Date(startIso)
  const end = new Date(endIso)
  const day = new Intl.DateTimeFormat('en-CA', { timeZone, dateStyle: 'short' })
  if (day.format(start) === day.format(end)) {
    const time = new Intl.DateTimeFormat(locale, { timeStyle: 'short', timeZone })
    return `${formatDateTime(startIso, timeZone, locale)} – ${time.format(end)}`
  }
  return `${formatDateTime(startIso, timeZone, locale)} – ${formatDateTime(endIso, timeZone, locale)}`
}

export function formatRelative(iso: string, now: Date = new Date(), locale = DEFAULT_LOCALE): string {
  const seconds = Math.round((new Date(iso).getTime() - now.getTime()) / 1000)
  const rtf = new Intl.RelativeTimeFormat(locale, { numeric: 'auto' })
  const units: [Intl.RelativeTimeFormatUnit, number][] = [
    ['year', 31_536_000], ['month', 2_592_000], ['week', 604_800], ['day', 86_400], ['hour', 3_600], ['minute', 60],
  ]
  for (const [unit, size] of units) {
    if (Math.abs(seconds) >= size) return rtf.format(Math.round(seconds / size), unit)
  }
  return rtf.format(seconds, 'second')
}

/** Amounts are integers in minor units (cents). */
export function formatMoney(minor: number, currency = 'EUR', locale = DEFAULT_LOCALE): string {
  return new Intl.NumberFormat(locale, { style: 'currency', currency }).format(minor / 100)
}

export function formatNumber(value: number, locale = DEFAULT_LOCALE): string {
  return new Intl.NumberFormat(locale).format(value)
}

export function initials(name: string): string {
  return name
    .split(/\s+/)
    .filter(Boolean)
    .slice(0, 2)
    .map((part) => part[0]!.toUpperCase())
    .join('')
}
