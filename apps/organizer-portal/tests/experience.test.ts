import { describe, expect, it } from 'vitest'
import { mount } from '@vue/test-utils'
import { cleanTranslated, festivalDay, groupByDay, missingLocales, pick, utcToZoned, zonedToUtc, type Locale, type Performance } from '../src/pages/org/events/experience/experience'
import TranslatedField from '../src/pages/org/events/experience/TranslatedField.vue'

const perf = (id: string, starts_at: string): Performance => ({ id, artist: 'a', stage: 's', starts_at, ends_at: starts_at, title: null, description: null, status: 'scheduled', changed_at: null })

describe('translations', () => {
  it('falls back to the default language, then any language', () => {
    expect(pick({ nl: 'Inkom', en: 'Entrance' }, 'en')).toBe('Entrance')
    expect(pick({ nl: 'Inkom' }, 'fr')).toBe('Inkom')
    expect(pick({ fr: 'Entrée' }, 'en', 'nl')).toBe('Entrée')
    expect(pick(null, 'nl')).toBe('')
  })

  it('cleans to enabled languages and reports gaps', () => {
    expect(cleanTranslated({ nl: ' Inkom ', en: '', de: 'Eingang' }, ['nl', 'en'])).toEqual({ nl: 'Inkom' })
    expect(missingLocales({ nl: 'Inkom', en: ' ' }, ['nl', 'en', 'fr'])).toEqual(['en', 'fr'])
  })
})

describe('event time zone', () => {
  it('converts between the event zone and UTC, also across daylight saving time', () => {
    expect(zonedToUtc('2027-07-09T21:00', 'Europe/Brussels')).toBe('2027-07-09T19:00:00Z') // CEST +2
    expect(zonedToUtc('2027-12-18T21:00', 'Europe/Brussels')).toBe('2027-12-18T20:00:00Z') // CET +1
    expect(utcToZoned('2027-07-09T19:00:00Z', 'Europe/Brussels')).toBe('2027-07-09T21:00')
    expect(utcToZoned(zonedToUtc('2027-03-28T12:30', 'Europe/Brussels'), 'Europe/Brussels')).toBe('2027-03-28T12:30')
  })

  it('puts late-night shows on the previous festival day', () => {
    expect(festivalDay('2027-07-09T23:30:00Z', 'Europe/Brussels')).toBe('2027-07-09') // 01:30 local
    expect(festivalDay('2027-07-10T04:30:00Z', 'Europe/Brussels')).toBe('2027-07-10') // 06:30 local
    const days = groupByDay([perf('late', '2027-07-09T23:30:00Z'), perf('early', '2027-07-09T14:00:00Z'), perf('sat', '2027-07-10T14:00:00Z')], 'Europe/Brussels')
    expect(days.map((d) => [d.day, d.items.map((p) => p.id)])).toEqual([['2027-07-09', ['early', 'late']], ['2027-07-10', ['sat']]])
  })
})

describe('TranslatedField', () => {
  it('edits one language at a time and marks missing translations accessibly', async () => {
    const wrapper = mount(TranslatedField, {
      props: { label: 'Titel', locales: ['nl', 'en'] as Locale[], defaultLocale: 'nl' as Locale, required: true, modelValue: { nl: 'Welkom' }, 'onUpdate:modelValue': (v: object) => wrapper.setProps({ modelValue: v }) },
    })
    const tabs = wrapper.findAll('[role="tab"]')
    expect(tabs.map((t) => t.text().replace(/\s+/g, ' '))).toEqual(['nl', 'en (leeg)'])
    expect(tabs[0]!.attributes('aria-selected')).toBe('true')
    expect((wrapper.find('input').element as HTMLInputElement).value).toBe('Welkom')
    expect(wrapper.find('input').attributes('lang')).toBe('nl')
    expect(wrapper.find('label').attributes('for')).toBe(wrapper.find('input').attributes('id'))

    await tabs[1]!.trigger('click')
    await wrapper.find('input').setValue('Welcome')
    expect(wrapper.props('modelValue')).toEqual({ nl: 'Welkom', en: 'Welcome' })
    expect(wrapper.find('input').attributes('lang')).toBe('en')
  })

  it('hides the language switch for a single language', () => {
    const wrapper = mount(TranslatedField, { props: { label: 'Naam', locales: ['nl'] as Locale[], defaultLocale: 'nl' as Locale, modelValue: {} } })
    expect(wrapper.find('[role="tablist"]').exists()).toBe(false)
  })
})
