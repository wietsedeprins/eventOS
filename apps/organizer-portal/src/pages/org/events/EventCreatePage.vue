<script setup lang="ts">
import { useRouter } from 'vue-router'
import type { EventSummary, Item } from '@eventos/web-core'
import { UiButton, UiPageHeader, useAsync, useToast } from '@eventos/web-ui'
import { api } from '../../../api'
import EventForm from '../../../components/EventForm.vue'
import { currentOrganization } from '../../../organizations'

const props = defineProps<{ org: string }>()
const router = useRouter()
const toast = useToast()

const create = useAsync(async (payload: Record<string, unknown>) => {
  const event = (await api.post<Item<EventSummary>>(`/organizations/${props.org}/events`, payload)).data
  toast.success('Evenement aangemaakt als concept.')
  await router.push({ name: 'event', params: { org: props.org, event: event.id } })
})
</script>

<template>
  <div class="mx-auto max-w-3xl">
    <UiPageHeader title="Nieuw evenement" description="Het evenement start als concept. Publiceer het wanneer alles klaar is." :back="{ label: 'Evenementen', to: { name: 'events', params: { org } } }" />
    <EventForm
      :defaults="{
        timezone: currentOrganization?.default_timezone ?? 'Europe/Brussels',
        currency: currentOrganization?.default_currency ?? 'EUR',
        country: currentOrganization?.country ?? 'BE',
      }"
      submit-label="Evenement aanmaken"
      :loading="create.loading.value"
      :message="create.message.value"
      :field-error="create.field"
      @submit="create.run"
    >
      <template #secondary>
        <UiButton variant="secondary" :to="{ name: 'events', params: { org } }">Annuleren</UiButton>
      </template>
    </EventForm>
  </div>
</template>
