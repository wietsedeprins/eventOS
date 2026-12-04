<script setup lang="ts">
import { onMounted, ref } from 'vue'
import { errorMessage, formatDate, formatMoney, formatNumber, formatRange, roleLabel, subscriptionStatusLabels, Permission, type Dashboard, type Item } from '@eventos/web-core'
import { UiAlert, UiButton, UiCard, UiEmptyState, UiIcon, UiPageHeader, UiSpinner, UiStatCard, UiStatusBadge } from '@eventos/web-ui'
import { api, session } from '../../api'
import ActivityList from '../../components/ActivityList.vue'
import EventStatusBadge from '../../components/EventStatusBadge.vue'
import { can } from '../../organizations'

const props = defineProps<{ org: string }>()
const dashboard = ref<Dashboard | null>(null)
const error = ref<string | null>(null)

onMounted(async () => {
  try {
    dashboard.value = (await api.get<Item<Dashboard>>(`/organizations/${props.org}/dashboard`)).data
  } catch (e) {
    error.value = errorMessage(e)
  }
})

const firstName = session.user.value?.name.split(' ')[0] ?? ''
</script>

<template>
  <div>
    <UiPageHeader :title="`Welkom, ${firstName}`" :description="dashboard ? `${dashboard.organization.name} · ${roleLabel(dashboard.membership.role)}` : undefined">
      <template #actions>
        <UiButton v-if="can(Permission.EventsCreate)" icon="plus" :to="{ name: 'event-create', params: { org } }">Nieuw evenement</UiButton>
      </template>
    </UiPageHeader>

    <UiAlert v-if="error" tone="danger">{{ error }}</UiAlert>
    <div v-else-if="!dashboard" class="flex justify-center py-20 text-slate-400"><UiSpinner :size="28" /></div>

    <div v-else class="space-y-6">
      <div class="grid gap-4 sm:grid-cols-2 xl:grid-cols-4">
        <UiStatCard label="Evenementen" icon="calendar" :value="formatNumber(dashboard.stats.events_total)" :hint="`${dashboard.stats.events_by_status.live} live · ${dashboard.stats.events_by_status.published} gepubliceerd`" :to="{ name: 'events', params: { org } }" />
        <UiStatCard label="Komende evenementen" icon="clock" :value="formatNumber(dashboard.stats.events_upcoming)" hint="Concept of gepubliceerd" />
        <UiStatCard v-if="dashboard.stats.members_active !== null" label="Actieve medewerkers" icon="users" :value="formatNumber(dashboard.stats.members_active)" :to="{ name: 'members', params: { org } }" />
        <UiStatCard v-if="dashboard.stats.invitations_pending !== null" label="Openstaande uitnodigingen" icon="mail" :value="formatNumber(dashboard.stats.invitations_pending)" :to="{ name: 'invitations', params: { org } }" />
      </div>

      <div class="grid gap-6 lg:grid-cols-3">
        <UiCard class="min-w-0 lg:col-span-2" title="Komende evenementen" :padded="false">
          <template #actions>
            <UiButton variant="ghost" size="sm" :to="{ name: 'events', params: { org } }">Alles bekijken</UiButton>
          </template>
          <UiEmptyState v-if="dashboard.upcoming_events.length === 0" icon="calendar" title="Geen komende evenementen" description="Maak een evenement aan om te starten.">
            <UiButton v-if="can(Permission.EventsCreate)" size="sm" icon="plus" :to="{ name: 'event-create', params: { org } }">Nieuw evenement</UiButton>
          </UiEmptyState>
          <ul v-else class="divide-y divide-slate-100">
            <li v-for="event in dashboard.upcoming_events" :key="event.id">
              <RouterLink :to="{ name: 'event', params: { org, event: event.id } }" class="flex items-center gap-4 px-5 py-4 hover:bg-slate-50">
                <div class="flex size-12 shrink-0 flex-col items-center justify-center rounded-lg bg-brand/10 text-brand">
                  <span class="text-[10px] font-semibold uppercase">{{ new Intl.DateTimeFormat('nl-BE', { month: 'short', timeZone: event.timezone }).format(new Date(event.starts_at)) }}</span>
                  <span class="text-lg leading-none font-bold">{{ new Intl.DateTimeFormat('nl-BE', { day: 'numeric', timeZone: event.timezone }).format(new Date(event.starts_at)) }}</span>
                </div>
                <div class="min-w-0 flex-1">
                  <p class="truncate font-medium text-slate-900">{{ event.name }}</p>
                  <p class="truncate text-sm text-slate-500">
                    {{ formatRange(event.starts_at, event.ends_at, event.timezone) }}
                    <template v-if="event.location.city"> · {{ event.location.city }}</template>
                  </p>
                </div>
                <EventStatusBadge :status="event.status" />
                <UiIcon name="chevron-right" class="hidden text-slate-300 sm:block" />
              </RouterLink>
            </li>
          </ul>
        </UiCard>

        <div class="min-w-0 space-y-6">
          <UiCard v-if="dashboard.subscription" title="Abonnement">
            <div class="flex items-start justify-between gap-4">
              <div>
                <p class="text-lg font-semibold">{{ dashboard.subscription.plan.name }}</p>
                <p class="text-sm text-slate-500">{{ formatMoney(dashboard.subscription.plan.price_monthly.amount, dashboard.subscription.plan.price_monthly.currency) }} / maand</p>
              </div>
              <UiStatusBadge :status="dashboard.subscription.status" :labels="subscriptionStatusLabels" />
            </div>
            <p v-if="dashboard.subscription.trial_ends_at" class="mt-3 text-sm text-slate-500">Proefperiode tot {{ formatDate(dashboard.subscription.trial_ends_at) }}</p>
          </UiCard>

          <UiCard v-if="dashboard.recent_activity" title="Recente activiteit">
            <template #actions>
              <UiButton v-if="can(Permission.AuditView)" variant="ghost" size="sm" :to="{ name: 'activity', params: { org } }">Alles</UiButton>
            </template>
            <p v-if="dashboard.recent_activity.length === 0" class="text-sm text-slate-500">Nog geen activiteit.</p>
            <ActivityList v-else :entries="dashboard.recent_activity" />
          </UiCard>

          <UiCard v-if="!dashboard.subscription && !dashboard.recent_activity" title="Jouw rol">
            <p class="text-sm text-slate-600">
              Als {{ roleLabel(dashboard.membership.role).toLowerCase() }} zie je de evenementen waaraan je bent toegewezen.
            </p>
          </UiCard>
        </div>
      </div>
    </div>
  </div>
</template>
