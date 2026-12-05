<script setup lang="ts">
/**
 * Create/edit form for an event. Start and end are entered in the EVENT's timezone
 * and sent to the API as UTC instants.
 */
import { computed, reactive, ref } from 'vue'
import { fromLocalInput, toLocalInput, type EventSummary } from '@eventos/web-core'
import { UiAlert, UiButton, UiCard, UiInput, UiSelect, UiTextarea } from '@eventos/web-ui'
import { countryOptions, currencyOptions, timezoneOptions } from '../options'

const props = defineProps<{
  event?: EventSummary
  defaults: { timezone: string; currency: string; country: string }
  submitLabel: string
  loading?: boolean
  disabled?: boolean
  message?: string | null
  fieldError: (name: string) => string | undefined
}>()
const emit = defineEmits<{ submit: [payload: Record<string, unknown>] }>()

const timezone = props.event?.timezone ?? props.defaults.timezone
const form = reactive({
  name: props.event?.name ?? '',
  description: props.event?.description ?? '',
  visitor_info: props.event?.visitor_info ?? '',
  venue: props.event?.location.venue ?? '',
  address_line: props.event?.location.address_line ?? '',
  postal_code: props.event?.location.postal_code ?? '',
  city: props.event?.location.city ?? '',
  country: props.event?.location.country ?? props.defaults.country,
  latitude: props.event?.location.latitude?.toString() ?? '',
  longitude: props.event?.location.longitude?.toString() ?? '',
  timezone,
  currency: props.event?.currency ?? props.defaults.currency,
  starts_at: toLocalInput(props.event?.starts_at, timezone),
  ends_at: toLocalInput(props.event?.ends_at, timezone),
})
const localError = ref<string | null>(null)
const zones = computed(() => timezoneOptions(form.timezone))

function submit(): void {
  localError.value = null
  if (!form.starts_at || !form.ends_at) {
    localError.value = 'Vul een start- en eindmoment in.'
    return
  }
  const nullable = (value: string) => (value.trim() === '' ? null : value.trim())
  const number = (value: string) => (value.trim() === '' ? null : Number(value.replace(',', '.')))
  emit('submit', {
    name: form.name.trim(),
    description: nullable(form.description),
    visitor_info: nullable(form.visitor_info),
    venue: nullable(form.venue),
    address_line: nullable(form.address_line),
    postal_code: nullable(form.postal_code),
    city: nullable(form.city),
    country: nullable(form.country),
    latitude: number(form.latitude),
    longitude: number(form.longitude),
    timezone: form.timezone,
    currency: form.currency,
    starts_at: fromLocalInput(form.starts_at, form.timezone),
    ends_at: fromLocalInput(form.ends_at, form.timezone),
  })
}
</script>

<template>
  <form class="space-y-6" novalidate @submit.prevent="submit">
    <UiAlert v-if="message || localError" tone="danger">{{ message ?? localError }}</UiAlert>
    <fieldset :disabled class="space-y-6">
      <UiCard title="Algemeen">
        <div class="grid gap-4">
          <UiInput v-model="form.name" label="Naam" required maxlength="160" :error="fieldError('name')" />
          <UiTextarea v-model="form.description" label="Omschrijving" hint="Zichtbaar voor je team en voor bezoekers in de app." :rows="4" :error="fieldError('description')" />
          <UiTextarea v-model="form.visitor_info" label="Bezoekersinformatie" hint="Praktische info in de bezoekersapp: openingsuren, toegang, bekers, EHBO…" :rows="4" :error="fieldError('visitor_info')" />
        </div>
      </UiCard>

      <UiCard title="Tijdstippen" :description="`Tijden in de tijdzone van het evenement (${form.timezone}).`">
        <div class="grid gap-4 sm:grid-cols-2">
          <UiInput v-model="form.starts_at" label="Start" type="datetime-local" required :error="fieldError('starts_at')" />
          <UiInput v-model="form.ends_at" label="Einde" type="datetime-local" required :min="form.starts_at" :error="fieldError('ends_at')" />
          <UiSelect v-model="form.timezone" label="Tijdzone" :options="zones" :error="fieldError('timezone')" />
          <UiSelect v-model="form.currency" label="Munteenheid" :options="currencyOptions" :error="fieldError('currency')" />
        </div>
      </UiCard>

      <UiCard title="Locatie">
        <div class="grid gap-4 sm:grid-cols-6">
          <div class="sm:col-span-6"><UiInput v-model="form.venue" label="Locatie / zaal" placeholder="bv. Citadelpark" :error="fieldError('venue')" /></div>
          <div class="sm:col-span-4"><UiInput v-model="form.address_line" label="Adres" autocomplete="street-address" :error="fieldError('address_line')" /></div>
          <div class="sm:col-span-2"><UiInput v-model="form.postal_code" label="Postcode" autocomplete="postal-code" :error="fieldError('postal_code')" /></div>
          <div class="sm:col-span-4"><UiInput v-model="form.city" label="Gemeente" autocomplete="address-level2" :error="fieldError('city')" /></div>
          <div class="sm:col-span-2"><UiSelect v-model="form.country" label="Land" :options="countryOptions" :error="fieldError('country')" /></div>
          <div class="sm:col-span-3"><UiInput v-model="form.latitude" label="Breedtegraad" inputmode="decimal" placeholder="51.0384" hint="Optioneel, voor kaarten en navigatie." :error="fieldError('latitude')" /></div>
          <div class="sm:col-span-3"><UiInput v-model="form.longitude" label="Lengtegraad" inputmode="decimal" placeholder="3.7224" :error="fieldError('longitude')" /></div>
        </div>
      </UiCard>
    </fieldset>

    <div class="flex justify-end gap-2">
      <slot name="secondary" />
      <UiButton type="submit" :loading :disabled>{{ submitLabel }}</UiButton>
    </div>
  </form>
</template>
