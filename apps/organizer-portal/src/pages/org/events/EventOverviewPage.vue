<script setup lang="ts">
import { computed, inject } from 'vue'
import { eventStatusLabels, formatDateTime } from '@eventos/web-core'
import { UiAlert, UiButton, UiCard, UiDescriptionList, UiIcon } from '@eventos/web-ui'
import { eventContextKey } from './eventContext'

defineProps<{ org: string; event: string }>()
const context = inject(eventContextKey)!
const ev = computed(() => context.event.value!)

const address = computed(() => {
  const l = ev.value.location
  return [l.address_line, [l.postal_code, l.city].filter(Boolean).join(' '), l.country].filter(Boolean).join(', ')
})

const mapUrl = computed(() => {
  const l = ev.value.location
  if (l.latitude !== null && l.longitude !== null) {
    return `https://www.openstreetmap.org/?mlat=${l.latitude}&mlon=${l.longitude}#map=16/${l.latitude}/${l.longitude}`
  }
  return address.value ? `https://www.openstreetmap.org/search?query=${encodeURIComponent(address.value)}` : null
})
</script>

<template>
  <div class="grid gap-6 lg:grid-cols-3">
    <div class="min-w-0 space-y-6 lg:col-span-2">
      <UiAlert v-if="!ev.is_editable" tone="info">Dit evenement is {{ eventStatusLabels[ev.status].toLowerCase() }} en kan niet meer gewijzigd worden.</UiAlert>
      <UiCard title="Omschrijving">
        <p v-if="ev.description" class="text-sm whitespace-pre-line text-slate-700">{{ ev.description }}</p>
        <p v-else class="text-sm text-slate-500">Nog geen omschrijving.</p>
      </UiCard>
      <UiCard title="Planning">
        <UiDescriptionList
          :columns="2"
          :items="[
            { label: 'Start', value: formatDateTime(ev.starts_at, ev.timezone) },
            { label: 'Einde', value: formatDateTime(ev.ends_at, ev.timezone) },
            { label: 'Tijdzone', value: ev.timezone },
            { label: 'Munteenheid', value: ev.currency },
          ]"
        />
      </UiCard>
    </div>
    <div class="min-w-0 space-y-6">
      <UiCard title="Locatie">
        <div class="flex items-start gap-3">
          <div class="rounded-lg bg-brand/10 p-2 text-brand"><UiIcon name="map-pin" /></div>
          <div class="min-w-0 text-sm">
            <p class="font-medium text-slate-900">{{ ev.location.venue ?? 'Geen locatie' }}</p>
            <p v-if="address" class="text-slate-500">{{ address }}</p>
            <p v-if="ev.location.latitude !== null" class="mt-1 font-mono text-xs text-slate-400">{{ ev.location.latitude }}, {{ ev.location.longitude }}</p>
          </div>
        </div>
        <template v-if="mapUrl" #footer>
          <UiButton variant="secondary" size="sm" icon="external" :href="mapUrl">Op kaart bekijken</UiButton>
        </template>
      </UiCard>
      <UiCard title="Details">
        <UiDescriptionList
          :items="[
            { label: 'Status', value: eventStatusLabels[ev.status] },
            { label: 'Slug', value: ev.slug },
            { label: 'Aangemaakt', value: formatDateTime(ev.created_at) },
          ]"
        />
      </UiCard>
    </div>
  </div>
</template>
