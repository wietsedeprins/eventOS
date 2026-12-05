/**
 * Types and helpers for the visitor app content screens (program, info, news, app settings).
 * Translatable texts are objects per language: { nl: 'Inkom', en: 'Entrance' }.
 */
export type Locale = 'nl' | 'en' | 'fr' | 'de'
export type Translated = Partial<Record<Locale, string>>

export const localeLabels: Record<Locale, string> = { nl: 'Nederlands', en: 'English', fr: 'Français', de: 'Deutsch' }
export const supportedLocales: Locale[] = ['nl', 'en', 'fr', 'de']

export interface ExperienceSettings {
  default_locale: Locale
  locales: Locale[]
  branding: {
    display_name: string | null
    primary_color: string
    accent_color: string
    logo_url: string | null
    typography?: { font_family: string; heading_font_family: string }
    welcome?: { title: Partial<Record<Locale, string>>; text: Partial<Record<Locale, string>>; image_url: string | null }
  }
  event_branding: {
    primary_color: string | null
    accent_color: string | null
    logo_url: string | null
    font_family?: string | null
    heading_font_family?: string | null
    welcome_title?: Partial<Record<Locale, string>>
    welcome_text?: Partial<Record<Locale, string>>
    welcome_image_url?: string | null
  }
  contact: Contact
  content_version: number
  content_updated_at: string | null
}

export interface Contact {
  email: string | null
  phone: string | null
  emergency_phone: string | null
  website: string | null
  address: string | null
  hours: string | null
  socials: Partial<Record<'instagram' | 'facebook' | 'tiktok' | 'x' | 'youtube', string>>
}

export interface Stage { id: string; name: Translated; description: Translated | null; color: string | null; sort_order: number }
export interface Artist { id: string; name: string; bio: Translated | null; genre: string | null; country: string | null; image_url: string | null; links: Record<string, string>; published: boolean }
export interface Performance { id: string; artist: string; stage: string; starts_at: string; ends_at: string; title: Translated | null; description: Translated | null; status: 'scheduled' | 'cancelled'; changed_at: string | null }
export interface Program { event: { id: string; name: string; starts_at: string; ends_at: string; timezone: string }; stages: Stage[]; artists: Artist[]; performances: Performance[] }
export interface FaqItem { id: string; category: Translated | null; question: Translated; answer: Translated; sort_order: number; published: boolean }
export interface InfoPage { id: string; category: string; title: Translated; body: Translated; sort_order: number; published: boolean }
export interface PushNotification { id: string; kind: 'news' | 'program_change' | 'announcement'; title: Translated; body: Translated; audience: 'all' | 'favorites'; performance: string | null; status: 'queued' | 'sent' | 'failed'; recipients: number; delivered: number; failed: number; sent_at: string | null; created_at: string | null }
export interface NewsPost { id: string; title: Translated; body: Translated; pinned: boolean; published_at: string | null; status: 'draft' | 'published' | 'scheduled'; push?: PushNotification }
export interface PushMeta { subscribers: number; news_subscribers: number; program_subscribers: number; limit_per_hour: number; sent_last_hour: number }

export const infoCategoryLabels: Record<string, string> = {
  getting_there: 'Bereikbaarheid', parking: 'Parking', opening_hours: 'Openingsuren', tickets: 'Tickets',
  accessibility: 'Toegankelijkheid', facilities: 'Faciliteiten', food_drinks: 'Eten & drinken', safety: 'Veiligheid & EHBO',
  lost_found: 'Verloren voorwerpen', sustainability: 'Duurzaamheid', house_rules: 'Huisregels', other: 'Overige',
}

/** Text in the preferred language, else the default, else any. */
export function pick(value: Translated | null | undefined, locale: Locale, fallback: Locale = 'nl'): string {
  if (!value) return ''
  return value[locale] ?? value[fallback] ?? Object.values(value).find((v) => !!v) ?? ''
}

/** Languages that miss a translation (shown as a hint, not an error). */
export function missingLocales(value: Translated | null | undefined, locales: Locale[]): Locale[] {
  return locales.filter((l) => !(value?.[l] ?? '').trim())
}

/** Only the enabled languages, trimmed, without empty texts. */
export function cleanTranslated(value: Translated, locales: Locale[]): Translated {
  const out: Translated = {}
  for (const l of locales) {
    const text = (value[l] ?? '').trim()
    if (text) out[l] = text
  }
  return out
}

// --- Time zones -------------------------------------------------------------------------
// Performance times are entered in the event's time zone (not the browser's) and stored in UTC.

function offsetMinutes(date: Date, timeZone: string): number {
  const parts = new Intl.DateTimeFormat('en-US', { timeZone, hourCycle: 'h23', year: 'numeric', month: '2-digit', day: '2-digit', hour: '2-digit', minute: '2-digit', second: '2-digit' })
    .formatToParts(date)
    .reduce<Record<string, number>>((acc, p) => (p.type !== 'literal' ? { ...acc, [p.type]: Number(p.value) } : acc), {})
  const n = (k: string) => parts[k] ?? 0
  const asUtc = Date.UTC(n('year'), n('month') - 1, n('day'), n('hour'), n('minute'), n('second'))
  return Math.round((asUtc - date.getTime()) / 60000)
}

/** "2027-07-09T21:00" in the given zone → ISO UTC string. */
export function zonedToUtc(local: string, timeZone: string): string {
  const [d = '', t = '00:00'] = local.split('T')
  const [y = 1970, m = 1, day = 1] = d.split('-').map(Number)
  const [h = 0, min = 0] = t.split(':').map(Number)
  const guess = Date.UTC(y, m - 1, day, h, min)
  let utc = guess - offsetMinutes(new Date(guess), timeZone) * 60000
  utc = guess - offsetMinutes(new Date(utc), timeZone) * 60000 // second pass around DST changes
  return new Date(utc).toISOString().replace('.000Z', 'Z')
}

/** ISO UTC → "2027-07-09T21:00" in the given zone (for datetime-local inputs). */
export function utcToZoned(iso: string, timeZone: string): string {
  const date = new Date(iso)
  const shifted = new Date(date.getTime() + offsetMinutes(date, timeZone) * 60000)
  return shifted.toISOString().slice(0, 16)
}

/** Festival day of a performance: local date, shows before 06:00 belong to the previous day. */
export function festivalDay(iso: string, timeZone: string, dayStartsAtHour = 6): string {
  const local = new Date(new Date(utcToZoned(iso, timeZone) + ':00Z').getTime() - dayStartsAtHour * 3600_000)
  return local.toISOString().slice(0, 10)
}

export function formatTime(iso: string, timeZone: string): string {
  return new Intl.DateTimeFormat('nl-BE', { timeZone, hour: '2-digit', minute: '2-digit' }).format(new Date(iso))
}

export function formatDay(day: string): string {
  return new Intl.DateTimeFormat('nl-BE', { weekday: 'long', day: 'numeric', month: 'long', timeZone: 'UTC' }).format(new Date(day + 'T12:00:00Z'))
}

/** Performances grouped per festival day, sorted by start time. */
export function groupByDay(performances: Performance[], timeZone: string): { day: string; items: Performance[] }[] {
  const days = new Map<string, Performance[]>()
  for (const p of [...performances].sort((a, b) => a.starts_at.localeCompare(b.starts_at))) {
    const day = festivalDay(p.starts_at, timeZone)
    days.set(day, [...(days.get(day) ?? []), p])
  }
  return [...days.entries()].map(([day, items]) => ({ day, items }))
}
