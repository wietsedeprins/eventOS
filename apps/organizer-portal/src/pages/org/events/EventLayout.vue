<script setup lang="ts">
import { computed, provide, ref, watch } from 'vue'
import { useRouter } from 'vue-router'
import { errorMessage, eventTransitionLabels, formatRange, ModuleKey, type EventStatus, type EventSummary, type Item } from '@eventos/web-core'
import { UiAlert, UiButton, UiPageHeader, UiSpinner, UiTabs, useConfirm, useToast } from '@eventos/web-ui'
import { api } from '../../../api'
import EventStatusBadge from '../../../components/EventStatusBadge.vue'
import { hasModule } from '../../../organizations'
import { eventContextKey } from './eventContext'

const props = defineProps<{ org: string; event: string }>()
const router = useRouter()
const toast = useToast()
const { confirm } = useConfirm()

const current = ref<EventSummary | null>(null)
const error = ref<string | null>(null)
const changing = ref<EventStatus | null>(null)

async function reload(): Promise<void> {
  try {
    current.value = (await api.get<Item<EventSummary>>(`/organizations/${props.org}/events/${props.event}`)).data
    error.value = null
  } catch (e) {
    error.value = errorMessage(e)
  }
}
watch(() => props.event, reload, { immediate: true })
provide(eventContextKey, { event: current, reload, replace: (e) => (current.value = e) })

const tabs = computed(() => {
  const p = { org: props.org, event: props.event }
  const list = [{ label: 'Overzicht', to: { name: 'event', params: p }, exact: true }]
  // Closed, cancelled and archived events can no longer be changed: no edit tab then.
  if (current.value?.abilities?.update && current.value.is_editable) list.push({ label: 'Bewerken', to: { name: 'event-edit', params: p }, exact: true })
  if (current.value?.abilities?.view_members) list.push({ label: 'Team', to: { name: 'event-team', params: p }, exact: true })
  // Visitor app content: readable by everyone who sees the event, editable with event.content.manage.
  // Hidden when the plan has no event experience module.
  if (hasModule(ModuleKey.Experience)) {
    list.push(
      { label: 'Programma', to: { name: 'event-program', params: p }, exact: true },
      { label: 'Info & FAQ', to: { name: 'event-info', params: p }, exact: true },
      { label: 'Nieuws & push', to: { name: 'event-news', params: p }, exact: true },
      { label: 'App', to: { name: 'event-app', params: p }, exact: true },
    )
  }
  return list
})

const confirmations: Partial<Record<EventStatus, string>> = {
  cancelled: 'Het evenement wordt geannuleerd. Dit kan niet ongedaan gemaakt worden.',
  archived: 'Het evenement wordt gearchiveerd en kan daarna niet meer gewijzigd worden.',
  closed: 'Het evenement wordt afgesloten. Daarna kan je het enkel nog archiveren.',
  live: 'Het evenement gaat live.',
}

async function transition(target: EventStatus): Promise<void> {
  if (!current.value) return
  const message = confirmations[target]
  if (message) {
    const { confirmed } = await confirm({
      title: `${eventTransitionLabels[target]}?`,
      message,
      confirmLabel: eventTransitionLabels[target],
      tone: target === 'cancelled' || target === 'archived' ? 'danger' : 'primary',
    })
    if (!confirmed) return
  }
  changing.value = target
  try {
    current.value = (await api.post<Item<EventSummary>>(`/organizations/${props.org}/events/${props.event}/status`, { status: target })).data
    toast.success(`Status gewijzigd naar “${eventTransitionLabels[target].toLowerCase()}”.`)
  } catch (e) {
    toast.error(errorMessage(e))
  } finally {
    changing.value = null
  }
}

async function remove(): Promise<void> {
  const { confirmed } = await confirm({
    title: 'Concept verwijderen?',
    message: 'Dit conceptevenement wordt verwijderd.',
    confirmLabel: 'Verwijderen',
    tone: 'danger',
  })
  if (!confirmed) return
  try {
    await api.delete(`/organizations/${props.org}/events/${props.event}`)
    toast.success('Evenement verwijderd.')
    await router.push({ name: 'events', params: { org: props.org } })
  } catch (e) {
    toast.error(errorMessage(e))
  }
}

const transitionOrder: EventStatus[] = ['published', 'live', 'closed', 'draft', 'archived', 'cancelled']
const transitions = computed(() => transitionOrder.filter((s) => current.value?.allowed_transitions.includes(s)))
</script>

<template>
  <div>
    <UiAlert v-if="error" tone="danger">{{ error }}</UiAlert>
    <div v-else-if="!current" class="flex justify-center py-20 text-slate-400"><UiSpinner :size="28" /></div>
    <template v-else>
      <UiPageHeader
        :title="current.name"
        :description="`${formatRange(current.starts_at, current.ends_at, current.timezone)}${current.location.city ? ' · ' + current.location.city : ''}`"
        :back="{ label: 'Evenementen', to: { name: 'events', params: { org } } }"
      >
        <template #badge><EventStatusBadge :status="current.status" /></template>
        <template v-if="current.abilities?.change_status || current.abilities?.delete" #actions>
          <template v-if="current.abilities?.change_status">
            <UiButton
              v-for="(target, index) in transitions"
              :key="target"
              :variant="target === 'cancelled' ? 'ghost' : index === 0 ? 'primary' : 'secondary'"
              size="sm"
              :icon="target === 'archived' ? 'archive' : undefined"
              :loading="changing === target"
              :disabled="changing !== null"
              @click="transition(target)"
            >
              {{ eventTransitionLabels[target] }}
            </UiButton>
          </template>
          <UiButton v-if="current.abilities?.delete && current.status === 'draft'" variant="ghost" size="sm" icon="trash" @click="remove">Verwijderen</UiButton>
        </template>
      </UiPageHeader>
      <div class="mb-6"><UiTabs :tabs /></div>
      <RouterView />
    </template>
  </div>
</template>
