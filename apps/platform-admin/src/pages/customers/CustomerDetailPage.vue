<script setup lang="ts">
import { computed, onMounted, reactive, ref } from 'vue'
import { customerStatusLabels, errorMessage, formatDate, formatDateTime, formatMoney, subscriptionStatusLabels, type ModuleState } from '@eventos/web-core'
import { UiAlert, UiBadge, UiButton, UiCard, UiInput, UiModal, UiPageHeader, UiSelect, UiSpinner, UiStatCard, UiStatusBadge, useAsync, useToast } from '@eventos/web-ui'
import { api } from '../../api'
import { invoiceStatusLabels, monthLabel, type CustomerDetail } from '../../saas'

const props = defineProps<{ id: string }>()
const toast = useToast()
const customer = ref<CustomerDetail | null>(null)
const error = ref<string | null>(null)

async function load(): Promise<void> {
  try {
    customer.value = (await api.get<{ data: CustomerDetail }>(`/admin/customers/${props.id}`)).data
  } catch (e) {
    error.value = errorMessage(e)
  }
}
onMounted(load)

const currency = computed(() => customer.value?.default_currency ?? 'EUR')
const sourceLabels: Record<string, string> = { plan: 'pakket', override: 'uitzondering', no_plan: 'geen pakket', cancelled: 'opgezegd' }

// Module override
const moduleTarget = ref<ModuleState | null>(null)
const moduleForm = reactive({ mode: 'plan', reason: '' })
function editModule(m: ModuleState): void {
  moduleTarget.value = m
  Object.assign(moduleForm, { mode: m.source === 'override' ? (m.enabled ? 'on' : 'off') : 'plan', reason: '' })
}
const saveModule = useAsync(async () => {
  await api.put(`/admin/organizations/${props.id}/modules/${moduleTarget.value!.key}`, { mode: moduleForm.mode, reason: moduleForm.reason || null })
  moduleTarget.value = null
  toast.success('Module bijgewerkt.')
  await load()
})

// Limit override
const limitTarget = ref<CustomerDetail['limits'][number] | null>(null)
const limitForm = reactive({ mode: 'plan', value: '', reason: '' })
function editLimit(l: CustomerDetail['limits'][number]): void {
  limitTarget.value = l
  Object.assign(limitForm, { mode: l.source === 'override' ? (l.limit === null ? 'unlimited' : 'custom') : 'plan', value: l.limit === null ? '' : String(l.limit), reason: '' })
}
const saveLimit = useAsync(async () => {
  await api.put(`/admin/organizations/${props.id}/limits/${limitTarget.value!.key}`, {
    mode: limitForm.mode, value: limitForm.mode === 'custom' ? Number(limitForm.value) : null, reason: limitForm.reason || null,
  })
  limitTarget.value = null
  toast.success('Limiet bijgewerkt.')
  await load()
})

// Subscription status
const statusOpen = ref(false)
const statusForm = reactive({ status: 'active', reason: '' })
const statusOptions = [
  { value: 'active', label: 'Actief' },
  { value: 'past_due', label: 'Betaling achterstallig' },
  { value: 'cancelled', label: 'Opgezegd' },
]
const saveStatus = useAsync(async () => {
  await api.post(`/admin/organizations/${props.id}/subscription/status`, statusForm)
  statusOpen.value = false
  toast.success('Abonnementsstatus gewijzigd.')
  await load()
})
</script>

<template>
  <div>
    <UiAlert v-if="error" tone="danger">{{ error }}</UiAlert>
    <div v-else-if="!customer" class="flex justify-center py-20 text-slate-400"><UiSpinner :size="28" /></div>
    <template v-else>
      <UiPageHeader :title="customer.name" :description="`${customer.legal_name ?? customer.slug} · ${customer.country}${customer.vat_number ? ' · ' + customer.vat_number : ''} · klant sinds ${formatDate(customer.created_at)}`">
        <template #badge><UiStatusBadge :status="customer.customer_status" :labels="customerStatusLabels" /></template>
        <template #actions>
          <UiButton variant="secondary" icon="building" :to="{ name: 'organization', params: { id: customer.id } }">Organisatie</UiButton>
          <UiButton variant="secondary" icon="list" :to="{ name: 'invoices', query: { organization: customer.id } }">Facturatie</UiButton>
        </template>
      </UiPageHeader>

      <div class="mb-6 grid gap-4 sm:grid-cols-2 lg:grid-cols-4">
        <UiStatCard label="Pakket" :value="customer.subscription?.plan.name ?? 'Geen'" icon="ticket" />
        <UiStatCard label="Omzet 30 dagen" :value="formatMoney(customer.usage.totals.sales_volume, currency)" icon="chart" />
        <UiStatCard label="Opwaarderingen 30 dagen" :value="formatMoney(customer.usage.totals.topup_volume, currency)" icon="card" />
        <UiStatCard label="Gefactureerd 12 maanden" :value="formatMoney(customer.billing.approved_total_12m, 'EUR')" icon="activity" />
      </div>

      <div class="grid gap-6 lg:grid-cols-2">
        <UiCard title="Abonnement">
          <template v-if="customer.subscription">
            <div class="flex items-center justify-between">
              <div>
                <p class="font-semibold">{{ customer.subscription.plan.name }}</p>
                <p class="text-sm text-slate-500">{{ formatMoney(customer.subscription.plan.price_monthly.amount, customer.subscription.plan.price_monthly.currency) }} / maand</p>
              </div>
              <UiStatusBadge :status="customer.subscription.status" :labels="subscriptionStatusLabels" />
            </div>
            <p v-if="customer.subscription.trial_ends_at" class="mt-2 text-sm text-slate-500">Proefperiode tot {{ formatDate(customer.subscription.trial_ends_at) }}</p>
            <p v-if="customer.subscription.status_reason" class="mt-2 text-sm text-slate-600">Reden: {{ customer.subscription.status_reason }}<span v-if="customer.subscription.status_changed_at" class="text-slate-400"> ({{ formatDateTime(customer.subscription.status_changed_at) }})</span></p>
          </template>
          <p v-else class="text-sm text-slate-500">Geen abonnement: geen limieten, alle modules.</p>
          <template #footer>
            <div class="flex gap-2">
              <UiButton v-if="customer.subscription" size="sm" variant="secondary" @click="statusOpen = true">Status wijzigen</UiButton>
              <UiButton size="sm" variant="ghost" :to="{ name: 'organization', params: { id: customer.id } }">Pakket wijzigen</UiButton>
            </div>
          </template>
        </UiCard>

        <UiCard title="Limieten" description="Uitzonderingen gelden enkel voor deze klant en worden geaudit.">
          <ul class="divide-y divide-slate-100">
            <li v-for="l in customer.limits" :key="l.key" class="flex items-center justify-between gap-3 py-2.5 text-sm">
              <span class="font-medium">{{ l.name }}</span>
              <span class="flex items-center gap-2">
                <span class="tabular-nums">{{ l.used }} / {{ l.limit ?? '∞' }}</span>
                <UiBadge :tone="l.source === 'override' ? 'info' : 'neutral'">{{ sourceLabels[l.source] ?? l.source }}</UiBadge>
                <UiButton size="sm" variant="ghost" icon="pencil" :aria-label="`${l.name} aanpassen`" @click="editLimit(l)" />
              </span>
            </li>
          </ul>
        </UiCard>

        <UiCard title="Modules" class="lg:col-span-2">
          <div class="grid gap-x-8 sm:grid-cols-2">
            <div v-for="m in customer.modules" :key="m.key" class="flex items-center justify-between gap-3 border-b border-slate-100 py-2.5 text-sm">
              <span :class="m.enabled ? 'font-medium text-slate-900' : 'text-slate-400'">{{ m.name }}</span>
              <span class="flex items-center gap-2">
                <UiBadge :tone="m.enabled ? 'success' : 'neutral'">{{ m.enabled ? 'Aan' : 'Uit' }}</UiBadge>
                <UiBadge v-if="m.source === 'override'" tone="info">uitzondering</UiBadge>
                <UiButton size="sm" variant="ghost" icon="pencil" :aria-label="`${m.name} aanpassen`" @click="editModule(m)" />
              </span>
            </div>
          </div>
        </UiCard>

        <UiCard title="Facturatievoorbereiding" class="lg:col-span-2">
          <p v-if="!customer.billing.drafts.length" class="text-sm text-slate-500">Nog geen conceptfacturen.</p>
          <ul v-else class="divide-y divide-slate-100 text-sm">
            <li v-for="d in customer.billing.drafts" :key="d.id" class="flex items-center justify-between py-2.5">
              <RouterLink :to="{ name: 'invoices', query: { period: d.period, organization: customer.id } }" class="font-medium text-brand hover:underline">{{ monthLabel(d.period) }}</RouterLink>
              <span class="flex items-center gap-3">
                <span class="tabular-nums">{{ formatMoney(d.total.amount, d.total.currency) }}</span>
                <UiStatusBadge :status="d.status" :labels="invoiceStatusLabels" />
              </span>
            </li>
          </ul>
        </UiCard>
      </div>

      <UiModal :open="moduleTarget !== null" :title="`Module ${moduleTarget?.name ?? ''}`" @update:open="(v) => { if (!v) moduleTarget = null }">
        <form id="module-form" class="space-y-4" @submit.prevent="saveModule.run()">
          <UiAlert v-if="saveModule.message.value" tone="danger">{{ saveModule.message.value }}</UiAlert>
          <UiSelect v-model="moduleForm.mode" label="Instelling" :options="[{ value: 'plan', label: 'Zoals het pakket' }, { value: 'on', label: 'Altijd aan voor deze klant' }, { value: 'off', label: 'Altijd uit voor deze klant' }]" />
          <UiInput v-if="moduleForm.mode !== 'plan'" v-model="moduleForm.reason" label="Reden" required maxlength="255" :error="saveModule.field('reason')" />
        </form>
        <template #footer>
          <UiButton variant="secondary" @click="moduleTarget = null">Annuleren</UiButton>
          <UiButton type="submit" form="module-form" :loading="saveModule.loading.value">Opslaan</UiButton>
        </template>
      </UiModal>

      <UiModal :open="limitTarget !== null" :title="`Limiet ${limitTarget?.name ?? ''}`" @update:open="(v) => { if (!v) limitTarget = null }">
        <form id="limit-form" class="space-y-4" @submit.prevent="saveLimit.run()">
          <UiAlert v-if="saveLimit.message.value" tone="danger">{{ saveLimit.message.value }}</UiAlert>
          <UiSelect v-model="limitForm.mode" label="Instelling" :options="[{ value: 'plan', label: 'Zoals het pakket' }, { value: 'custom', label: 'Eigen waarde' }, { value: 'unlimited', label: 'Onbeperkt' }]" />
          <UiInput v-if="limitForm.mode === 'custom'" v-model="limitForm.value" type="number" min="0" label="Maximum" :error="saveLimit.field('value')" />
          <UiInput v-if="limitForm.mode !== 'plan'" v-model="limitForm.reason" label="Reden" required maxlength="255" :error="saveLimit.field('reason')" />
        </form>
        <template #footer>
          <UiButton variant="secondary" @click="limitTarget = null">Annuleren</UiButton>
          <UiButton type="submit" form="limit-form" :loading="saveLimit.loading.value">Opslaan</UiButton>
        </template>
      </UiModal>

      <UiModal v-model:open="statusOpen" title="Abonnementsstatus wijzigen" description="Een opgezegd abonnement schakelt alle modules uit; lopende verkopen en wallets blijven werken.">
        <form id="status-form" class="space-y-4" @submit.prevent="saveStatus.run()">
          <UiAlert v-if="saveStatus.message.value" tone="danger">{{ saveStatus.message.value }}</UiAlert>
          <UiSelect v-model="statusForm.status" label="Nieuwe status" :options="statusOptions" :error="saveStatus.field('status')" />
          <UiInput v-model="statusForm.reason" label="Reden" required maxlength="255" :error="saveStatus.field('reason')" />
        </form>
        <template #footer>
          <UiButton variant="secondary" @click="statusOpen = false">Annuleren</UiButton>
          <UiButton type="submit" form="status-form" :loading="saveStatus.loading.value">Wijzigen</UiButton>
        </template>
      </UiModal>
    </template>
  </div>
</template>
