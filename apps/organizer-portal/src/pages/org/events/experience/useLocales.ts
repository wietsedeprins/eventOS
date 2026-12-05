import { ref } from 'vue'
import type { Item } from '@eventos/web-core'
import { api } from '../../../../api'
import type { ExperienceSettings, Locale } from './experience'

/** Enabled languages of an event, for the translatable fields. */
export function useLocales() {
  const locales = ref<Locale[]>(['nl'])
  const defaultLocale = ref<Locale>('nl')
  async function load(org: string, event: string): Promise<void> {
    const s = (await api.get<Item<ExperienceSettings>>(`/organizations/${org}/events/${event}/experience`)).data
    locales.value = s.locales
    defaultLocale.value = s.default_locale
  }
  return { locales, defaultLocale, load }
}
