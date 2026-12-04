import type { SelectOption } from '@eventos/web-ui'

export const countryOptions: SelectOption[] = [
  { value: 'BE', label: 'België' },
  { value: 'NL', label: 'Nederland' },
  { value: 'LU', label: 'Luxemburg' },
  { value: 'FR', label: 'Frankrijk' },
  { value: 'DE', label: 'Duitsland' },
]

export const currencyOptions: SelectOption[] = [
  { value: 'EUR', label: 'Euro (EUR)' },
  { value: 'GBP', label: 'Britse pond (GBP)' },
  { value: 'CHF', label: 'Zwitserse frank (CHF)' },
]

export const localeOptions: SelectOption[] = [
  { value: 'nl', label: 'Nederlands' },
  { value: 'fr', label: 'Frans' },
  { value: 'en', label: 'Engels' },
  { value: 'de', label: 'Duits' },
]

const preferred = ['Europe/Brussels', 'Europe/Amsterdam', 'Europe/Luxembourg', 'Europe/Paris', 'Europe/Berlin', 'Europe/London']

export function timezoneOptions(current?: string): SelectOption[] {
  const all = typeof Intl.supportedValuesOf === 'function' ? Intl.supportedValuesOf('timeZone') : preferred
  const zones = [...new Set([...preferred, ...(current ? [current] : []), ...all.filter((z) => z.startsWith('Europe/'))])]
  return zones.map((zone) => ({ value: zone, label: zone.replace('_', ' ') }))
}
