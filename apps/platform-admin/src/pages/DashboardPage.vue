<script setup lang="ts">
import { computed, onMounted, ref } from 'vue'
import {
  errorMessage, formatDate, formatMoney, formatNumber, isApiError,
  type AuditEntry, type Item, type Organization, type Paginated, type PlatformStats,
} from '@eventos/web-core'
import { UiAlert, UiButton, UiCard, UiEmptyState, UiPageHeader, UiSpinner, UiStatCard } from '@eventos/web-ui'
import { api } from '../api'
import { useOrganizationStatus } from '../actions'
import AuditTable from '../components/AuditTable.vue'
import WeeklyBarChart from '../components/WeeklyBarChart.vue'

const stats = ref<PlatformStats | null>(null)
const pending = ref<Organization[]>([])
const activity = ref<AuditEntry[]>([])
const error = ref<string | null>(null)
const changeStatus = useOrganizationStatus()

async function load(): Promise<void> {
  try {
    const [s, p, a] = await Promise.all([
      api.get<Item<PlatformStats>>('/admin/stats'),
      api.get<Paginated<Organization>>('/admin/organizations', { status: 'pending', limit: 5 }),
      api.get<Paginated<AuditEntry>>('/admin/audit-logs', { limit: 8 }),
    ])
    stats.value = s.data
    pending.value = p.data
    activity.value = a.data
  } catch (e) {
    // The admin boundary answers 404 to non-admins and to addresses outside the IP allowlist.
    error.value = isApiError(e) && e.status === 404 ? 'De platform-API weigert de toegang (geen platformbeheerder of IP-adres niet toegelaten).' : errorMessage(e)
  }
}
onMounted(load)

async function activate(organization: Organization): Promise<void> {
  if (await changeStatus(organization, 'active')) await load()
}

const planTotal = computed(() => stats.value?.subscriptions.by_plan.reduce((sum, p) => sum + p.count, 0) ?? 0)
const orgGrowth = computed(() => stats.value?.growth.map((g) => ({ week: g.week, value: g.organizations })) ?? [])
const userGrowth = computed(() => stats.value?.growth.map((g) => ({ week: g.week, value: g.users })) ?? [])
</script>

<template>
  <div>
    <UiPageHeader title="Platformoverzicht" description="Alle organisaties, gebruikers en evenementen op EventOS." />

    <UiAlert v-if="error" tone="danger">{{ error }}</UiAlert>
    <div v-else-if="!stats" class="flex justify-center py-20 text-slate-400"><UiSpinner :size="28" /></div>

    <div v-else class="space-y-6">
      <div class="grid gap-4 sm:grid-cols-2 xl:grid-cols-4">
        <UiStatCard
          label="Organisaties" icon="building" :value="formatNumber(stats.organizations.total)"
          :hint="`${stats.organizations.by_status.active} actief · ${stats.organizations.by_status.pending} wachtend`"
          :to="{ name: 'organizations' }"
        />
        <UiStatCard
          label="Gebruikers" icon="users" :value="formatNumber(stats.users.total)"
          :hint="`${stats.users.active_last_30_days} actief in 30 dagen`"
          :to="{ name: 'users' }"
        />
        <UiStatCard
          label="Evenementen" icon="calendar" :value="formatNumber(stats.events.total)"
          :hint="`${stats.events.by_status.live} live · ${stats.events.upcoming} gepland`"
          :to="{ name: 'events' }"
        />
        <UiStatCard
          label="Maandelijkse omzet (MRR)" icon="card" :value="formatMoney(stats.subscriptions.mrr.amount, stats.subscriptions.mrr.currency)"
          :hint="`${planTotal} lopende abonnementen`"
          :to="{ name: 'subscriptions' }"
        />
      </div>

      <div class="grid gap-6 lg:grid-cols-3">
        <UiCard class="min-w-0 lg:col-span-2" title="Groei" description="Nieuwe registraties per week, laatste 12 weken.">
          <div class="grid gap-8 sm:grid-cols-2">
            <WeeklyBarChart title="Nieuwe organisaties" :points="orgGrowth" />
            <WeeklyBarChart title="Nieuwe gebruikers" :points="userGrowth" />
          </div>
        </UiCard>

        <UiCard class="min-w-0" title="Abonnementen per plan">
          <ul class="space-y-3">
            <li v-for="plan in stats.subscriptions.by_plan" :key="plan.key">
              <div class="flex justify-between text-sm">
                <span class="font-medium text-slate-700">{{ plan.name }}</span>
                <span class="text-slate-900 tabular-nums">{{ formatNumber(plan.count) }}</span>
              </div>
              <div class="mt-1 h-2 rounded-full bg-slate-100">
                <div class="h-2 rounded-full bg-brand/70" :style="{ width: `${planTotal ? (plan.count / planTotal) * 100 : 0}%` }" />
              </div>
            </li>
            <li v-if="stats.subscriptions.by_plan.length === 0" class="text-sm text-slate-500">Nog geen abonnementen.</li>
          </ul>
        </UiCard>
      </div>

      <div class="grid gap-6 lg:grid-cols-3">
        <UiCard class="min-w-0" title="Wacht op activatie" :padded="false">
          <UiEmptyState v-if="pending.length === 0" icon="check" title="Niets te doen" description="Er zijn geen organisaties die op activatie wachten." />
          <ul v-else class="divide-y divide-slate-100">
            <li v-for="organization in pending" :key="organization.id" class="flex items-center gap-3 px-5 py-3">
              <RouterLink :to="{ name: 'organization', params: { id: organization.id } }" class="min-w-0 flex-1 hover:underline">
                <p class="truncate font-medium text-slate-900">{{ organization.name }}</p>
                <p class="text-xs text-slate-500">Aangemaakt op {{ formatDate(organization.created_at) }}</p>
              </RouterLink>
              <UiButton size="sm" variant="secondary" icon="check" @click="activate(organization)">Activeren</UiButton>
            </li>
          </ul>
        </UiCard>

        <UiCard class="min-w-0 lg:col-span-2" title="Recente activiteit" :padded="false">
          <template #actions><UiButton variant="ghost" size="sm" :to="{ name: 'audit-logs' }">Volledige auditlog</UiButton></template>
          <AuditTable :entries="activity" />
        </UiCard>
      </div>
    </div>
  </div>
</template>
