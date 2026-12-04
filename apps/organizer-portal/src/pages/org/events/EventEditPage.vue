<script setup lang="ts">
import { inject } from 'vue'
import { useRouter } from 'vue-router'
import type { EventSummary, Item } from '@eventos/web-core'
import { UiAlert, UiButton, useAsync, useToast } from '@eventos/web-ui'
import { api } from '../../../api'
import EventForm from '../../../components/EventForm.vue'
import { currentOrganization } from '../../../organizations'
import { eventContextKey } from './eventContext'

const props = defineProps<{ org: string; event: string }>()
const context = inject(eventContextKey)!
const router = useRouter()
const toast = useToast()

const save = useAsync(async (payload: Record<string, unknown>) => {
  const updated = (await api.patch<Item<EventSummary>>(`/organizations/${props.org}/events/${props.event}`, payload)).data
  context.replace(updated)
  toast.success('Wijzigingen opgeslagen.')
  await router.push({ name: 'event', params: { org: props.org, event: props.event } })
})
</script>

<template>
  <div v-if="context.event.value" class="max-w-3xl">
    <UiAlert v-if="!context.event.value.is_editable" tone="info" class="mb-6">Dit evenement kan in de huidige status niet meer gewijzigd worden.</UiAlert>
    <EventForm
      :key="context.event.value.id"
      :event="context.event.value"
      :defaults="{ timezone: currentOrganization?.default_timezone ?? 'Europe/Brussels', currency: 'EUR', country: 'BE' }"
      submit-label="Wijzigingen opslaan"
      :disabled="!context.event.value.is_editable"
      :loading="save.loading.value"
      :message="save.message.value"
      :field-error="save.field"
      @submit="save.run"
    >
      <template #secondary>
        <UiButton variant="secondary" :to="{ name: 'event', params: { org, event } }">Annuleren</UiButton>
      </template>
    </EventForm>
  </div>
</template>
