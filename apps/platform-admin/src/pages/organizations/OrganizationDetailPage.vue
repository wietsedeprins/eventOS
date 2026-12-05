<script setup lang="ts">
import { computed, onMounted, ref, watch } from 'vue'
import {
  errorMessage, formatDate, formatDateTime, formatMoney, formatNumber, formatRange, roleLabel,
  type AdminOrganizationDetail, type AuditEntry, type EventSummary, type Item, type OrganizationStatus, type Paginated, type Plan, type Subscription,
} from '@eventos/web-core'
import {
  UiAlert, UiButton, UiCard, UiDescriptionList, UiEmptyState, UiPageHeader, UiSelect, UiSpinner, UiStatCard, useAsync, useToast,
} from '@eventos/web-ui'
import { api } from '../../api'
import { useOrganizationStatus } from '../../actions'
import { organizationTransitionLabels, organizationTransitions } from '../../access'
import AuditTable from '../../components/AuditTable.vue'
import StatusBadge from '../../components/StatusBadge.vue'

const props = defineProps<{ id: string }>()
const toast = useToast()
const changeStatus = useOrganizationStatus()

const organization = ref<AdminOrganizationDetail | null>(null)
const history = ref<Subscription[]>([])
const plans = ref<Plan[]>([])
const events = ref<EventSummary[]>([])
const activity = ref<AuditEntry[]>([])
const error = ref<string | null>(null)
const selectedPlan = ref<string | null>(null)

async function load(): Promise<void> {
  error.value = null
  try {
    const [o, h, p, e, a] = await Promise.all([
      api.get<Item<AdminOrganizationDetail>>(`/admin/organizations/${props.id}`),
      api.get<{ data: Subscription[] }>(`/admin/organizations/${props.id}/subscriptions`),
      api.get<{ data: Plan[] }>('/admin/plans'),
      api.get<Paginated<EventSummary>>('/admin/events', { organization: props.id, limit: 10 }),
      api.get<Paginated<AuditEntry>>('/admin/audit-logs', { organization: props.id, limit: 10 }),
    ])
    organization.value = o.data
    history.value = h.data
    plans.value = p.data
    events.value = e.data
    activity.value = a.data
    selectedPlan.value = o.data.subscription?.plan.key ?? null
  } catch (e) {
    error.value = errorMessage(e)
  }
}
onMounted(load)
watch(() => props.id, load)

const transitions = computed(() => (organization.value ? organizationTransitions[organization.value.status] : []) as readonly OrganizationStatus[])

async function transition(target: OrganizationStatus): Promise<void> {
  if (organization.value && (await changeStatus(organization.value, target))) await load()
}

const planOptions = computed(() =>
  plans.value.filter((p) => p.is_active).map((p) => ({ value: p.key, label: `${p.name} · ${formatMoney(p.price_monthly.amount, p.price_monthly.currency)}/maand` })),
)

const changePlan = useAsync(async () => {
  if (!selectedPlan.value) return
  await api.post(`/admin/organizations/${props.id}/subscriptions`, { plan: selectedPlan.value })
  toast.success('Abonnement gewijzigd.')
  await load()
})

const details = computed(() => {
  const o = organization.value
  if (!o) return []
  return [
    { label: 'Juridische naam', value: o.legal_name },
    { label: 'Btw-nummer', value: o.vat_number },
    { label: 'Land', value: o.country },
    { label: 'Valuta', value: o.default_currency },
    { label: 'Tijdzone', value: o.default_timezone },
    { label: 'Taal', value: o.default_locale },
    { label: 'Aangemaakt', value: formatDateTime(o.created_at) },
    { label: 'Status gewijzigd', value: o.status_changed_at ? formatDateTime(o.status_changed_at) : null },
    { label: 'Reden statuswijziging', value: o.status_reason },
  ]
})
</script>

<template>
  <div>
    <UiAlert v-if="error" tone="danger">{{ error }}</UiAlert>
    <div v-else-if="!organization" class="flex justify-center py-20 text-slate-400"><UiSpinner :size="28" /></div>

    <template v-else>
      <UiPageHeader :title="organization.name" :description="organization.slug" :back="{ label: 'Organisaties', to: { name: 'organizations' } }">
        <template #badge><StatusBadge kind="organization" :status="organization.status" /></template>
        <template #actions>
          <UiButton
            v-for="target in transitions"
            :key="target"
            :variant="target === 'active' ? 'primary' : target === 'closed' ? 'danger' : 'secondary'"
            @click="transition(target)"
          >
            {{ organizationTransitionLabels[target] }}
          </UiButton>
        </template>
      </UiPageHeader>

      <UiAlert v-if="organization.status === 'suspended'" tone="danger" title="Opgeschort" class="mb-6">
        <p>Reden: {{ organization.status_reason ?? 'geen reden opgegeven' }}</p>
        <p>De leden kunnen gegevens nog lezen, maar niets meer wijzigen.</p>
      </UiAlert>
      <UiAlert v-else-if="organization.status === 'pending'" tone="warning" title="Wacht op activatie" class="mb-6">
        Deze organisatie werd aangemaakt maar is nog niet geactiveerd.
      </UiAlert>

      <div class="space-y-6">
        <div class="grid gap-4 sm:grid-cols-2 xl:grid-cols-4">
          <UiStatCard label="Leden" icon="users" :value="formatNumber(organization.counts.members)" />
          <UiStatCard label="Evenementen" icon="calendar" :value="formatNumber(organization.counts.events)" :to="{ name: 'events', query: { organization: organization.id } }" />
          <UiStatCard label="Live evenementen" icon="activity" :value="formatNumber(organization.counts.events_live)" />
          <UiStatCard label="Openstaande uitnodigingen" icon="mail" :value="formatNumber(organization.counts.invitations_pending)" />
        </div>

        <div class="grid gap-6 lg:grid-cols-3">
          <UiCard class="min-w-0 lg:col-span-2" title="Gegevens">
            <UiDescriptionList :items="details" :columns="2" />
          </UiCard>

          <UiCard class="min-w-0" title="Branding">
            <div class="flex items-center gap-4">
              <span
                class="inline-flex size-14 shrink-0 items-center justify-center overflow-hidden rounded-xl text-lg font-semibold text-white"
                :style="{ backgroundColor: organization.branding?.primary_color ?? '#64748B' }"
              >
                <img v-if="organization.branding?.logo_url" :src="organization.branding.logo_url" :alt="`Logo ${organization.name}`" class="size-full bg-white object-contain" />
                <template v-else>{{ organization.name.slice(0, 2).toUpperCase() }}</template>
              </span>
              <div class="space-y-1 text-sm">
                <p class="font-medium text-slate-900">{{ organization.branding?.display_name ?? organization.name }}</p>
                <p v-for="(color, label) in { Primair: organization.branding?.primary_color, Accent: organization.branding?.accent_color }" :key="label" class="flex items-center gap-2 text-slate-500">
                  <span class="size-3 rounded-full ring-1 ring-slate-200" :style="{ backgroundColor: color }" />{{ label }} <span class="font-mono text-xs">{{ color }}</span>
                </p>
              </div>
            </div>
          </UiCard>
        </div>

        <div class="grid gap-6 lg:grid-cols-3">
          <UiCard class="min-w-0" title="Beheerders" :padded="false">
            <UiEmptyState v-if="organization.administrators.length === 0" icon="user" title="Nog geen beheerder" description="De uitnodiging is nog niet aanvaard." />
            <ul v-else class="divide-y divide-slate-100">
              <li v-for="admin in organization.administrators" :key="admin.id">
                <RouterLink :to="{ name: 'user', params: { id: admin.id } }" class="flex items-center justify-between gap-3 px-5 py-3 hover:bg-slate-50">
                  <span class="min-w-0">
                    <span class="block truncate font-medium text-slate-900">{{ admin.name }}</span>
                    <span class="block truncate text-xs text-slate-500">{{ admin.email }}</span>
                  </span>
                  <span class="text-xs text-slate-500">{{ roleLabel('organization_admin') }}</span>
                </RouterLink>
              </li>
            </ul>
          </UiCard>

          <UiCard class="min-w-0 lg:col-span-2" title="Abonnement">
            <div class="grid gap-6 md:grid-cols-2">
              <div>
                <template v-if="organization.subscription">
                  <p class="text-lg font-semibold text-slate-900">{{ organization.subscription.plan.name }}</p>
                  <p class="text-sm text-slate-500">
                    {{ formatMoney(organization.subscription.plan.price_monthly.amount, organization.subscription.plan.price_monthly.currency) }} per maand
                    · sinds {{ formatDate(organization.subscription.started_at) }}
                  </p>
                  <StatusBadge class="mt-2" kind="subscription" :status="organization.subscription.status" />
                  <p v-if="organization.subscription.trial_ends_at" class="mt-2 text-sm text-slate-500">Proefperiode tot {{ formatDate(organization.subscription.trial_ends_at) }}</p>
                </template>
                <p v-else class="text-sm text-slate-500">Geen lopend abonnement.</p>
              </div>
              <form class="space-y-3" @submit.prevent="changePlan.run()">
                <UiSelect v-model="selectedPlan" label="Plan wijzigen" :options="planOptions" placeholder="Kies een plan" :error="changePlan.field('plan') ?? changePlan.message.value ?? undefined" />
                <UiButton type="submit" variant="secondary" :loading="changePlan.loading.value" :disabled="!selectedPlan || selectedPlan === organization.subscription?.plan.key">
                  Plan toepassen
                </UiButton>
              </form>
            </div>
            <div v-if="history.length > 1" class="mt-6 border-t border-slate-100 pt-4">
              <p class="mb-2 text-sm font-medium text-slate-700">Historiek</p>
              <ul class="space-y-1 text-sm text-slate-600">
                <li v-for="item in history" :key="item.id" class="flex justify-between gap-2">
                  <span>{{ item.plan.name }}</span>
                  <span class="text-slate-500">{{ formatDate(item.started_at) }} – {{ item.ended_at ? formatDate(item.ended_at) : 'nu' }}</span>
                </li>
              </ul>
            </div>
          </UiCard>
        </div>

        <UiCard title="Evenementen" :padded="false">
          <template #actions><UiButton variant="ghost" size="sm" :to="{ name: 'events', query: { organization: organization.id } }">Alles bekijken</UiButton></template>
          <UiEmptyState v-if="events.length === 0" icon="calendar" title="Nog geen evenementen" />
          <ul v-else class="divide-y divide-slate-100">
            <li v-for="event in events" :key="event.id" class="flex items-center justify-between gap-3 px-5 py-3">
              <div class="min-w-0">
                <p class="truncate font-medium text-slate-900">{{ event.name }}</p>
                <p class="text-xs text-slate-500">{{ formatRange(event.starts_at, event.ends_at, event.timezone) }}<template v-if="event.location.city"> · {{ event.location.city }}</template></p>
              </div>
              <StatusBadge kind="event" :status="event.status" />
            </li>
          </ul>
        </UiCard>

        <UiCard title="Activiteit" :padded="false">
          <template #actions><UiButton variant="ghost" size="sm" :to="{ name: 'audit-logs', query: { organization: organization.id } }">Volledige auditlog</UiButton></template>
          <AuditTable :entries="activity" :show-organization="false" />
        </UiCard>
      </div>
    </template>
  </div>
</template>
