<script setup lang="ts">
import { computed, onMounted, ref } from 'vue'
import { errorMessage, formatBps, formatMoney, formatNumber, type Entitlements, type Item, type Plan, type UsageReport } from '@eventos/web-core'
import { UiAlert, UiBadge, UiCard, UiIcon, UiPageHeader, UiSpinner, UiStatCard } from '@eventos/web-ui'
import { api } from '../../api'
import { currentOrganization, loadEntitlements } from '../../organizations'

const props = defineProps<{ org: string }>()
const entitlements = ref<Entitlements | null>(null)
const usage = ref<UsageReport | null>(null)
const plans = ref<Plan[]>([])
const moduleNames = ref<Record<string, { name: string; description: string }>>({})
const error = ref<string | null>(null)

onMounted(async () => {
  try {
    const [e, u, p] = await Promise.all([
      loadEntitlements(props.org, true),
      api.get<Item<UsageReport>>(`/organizations/${props.org}/usage?days=30`),
      api.get<{ data: Plan[]; meta: { modules: Record<string, { name: string; description: string }> } }>(`/organizations/${props.org}/plans`),
    ])
    entitlements.value = e
    usage.value = u.data
    plans.value = p.data
    moduleNames.value = p.meta.modules
  } catch (e) {
    error.value = errorMessage(e)
  }
})

const currency = computed(() => currentOrganization.value?.default_currency ?? 'EUR')
const sourceLabel: Record<string, string> = { plan: 'In je pakket', override: 'Afspraak met EventOS', no_plan: 'Zonder pakket', cancelled: 'Abonnement opgezegd' }

function percent(used: number, limit: number | null): number {
  return limit ? Math.min(100, Math.round((used / limit) * 100)) : 0
}

/** The busiest day in the window, for a small bar chart of sales volume. */
const maxVolume = computed(() => Math.max(1, ...(usage.value?.series.map((d) => d.sales_volume) ?? [0])))
</script>

<template>
  <div>
    <UiPageHeader title="Abonnement" description="Je pakket, de modules die erbij horen, je verbruik en de limieten. Wijzigen van pakket gebeurt via EventOS." />
    <UiAlert v-if="error" tone="danger">{{ error }}</UiAlert>
    <div v-else-if="!entitlements || !usage" class="flex justify-center py-20 text-slate-400"><UiSpinner :size="28" /></div>

    <div v-else class="space-y-6">
      <div class="grid gap-4 sm:grid-cols-2 lg:grid-cols-4">
        <UiStatCard label="Pakket" :value="entitlements.plan?.name ?? 'Geen pakket'" icon="package" />
        <UiStatCard label="Verkopen (30 dagen)" :value="formatNumber(usage.totals.sales_count)" icon="chart" />
        <UiStatCard label="Omzet (30 dagen)" :value="formatMoney(usage.totals.sales_volume, currency)" icon="card" />
        <UiStatCard label="Opwaarderingen (30 dagen)" :value="formatMoney(usage.totals.topup_volume, currency)" icon="activity" />
      </div>

      <div class="grid gap-6 lg:grid-cols-2">
        <UiCard title="Limieten" description="Wat je pakket toelaat en wat je ervan gebruikt.">
          <ul class="space-y-4">
            <li v-for="l in entitlements.limits" :key="l.key">
              <div class="flex items-baseline justify-between text-sm">
                <span class="font-medium text-slate-700">{{ l.name }}</span>
                <span class="tabular-nums text-slate-600">{{ l.used }} / {{ l.limit ?? 'onbeperkt' }}</span>
              </div>
              <div v-if="l.limit !== null" class="mt-1.5 h-2 overflow-hidden rounded-full bg-slate-100" role="progressbar" :aria-valuenow="l.used" :aria-valuemax="l.limit" :aria-label="l.name">
                <div class="h-full rounded-full" :class="percent(l.used, l.limit) >= 100 ? 'bg-red-500' : percent(l.used, l.limit) >= 80 ? 'bg-amber-500' : 'bg-brand'" :style="{ width: `${percent(l.used, l.limit)}%` }" />
              </div>
              <p v-if="l.limit !== null && l.used >= l.limit" class="mt-1 text-xs text-red-600">Limiet bereikt: nieuwe {{ l.name.toLowerCase() }} toevoegen kan pas na een upgrade.</p>
            </li>
          </ul>
        </UiCard>

        <UiCard title="Modules">
          <ul class="divide-y divide-slate-100">
            <li v-for="m in entitlements.modules" :key="m.key" class="flex items-start gap-3 py-3">
              <UiIcon :name="m.enabled ? 'check' : 'x'" :class="m.enabled ? 'text-emerald-600' : 'text-slate-400'" :size="18" />
              <div class="min-w-0 flex-1">
                <p class="text-sm font-medium" :class="m.enabled ? 'text-slate-900' : 'text-slate-500'">{{ m.name }}</p>
                <p class="text-xs text-slate-500">{{ m.description }}</p>
              </div>
              <UiBadge v-if="m.source === 'override'" tone="info">{{ sourceLabel[m.source] }}</UiBadge>
            </li>
          </ul>
        </UiCard>
      </div>

      <UiCard title="Omzet per dag" description="Kassaverkopen min terugbetalingen, laatste 30 dagen.">
        <div class="flex h-32 items-end gap-1" role="img" :aria-label="`Omzet per dag, totaal ${formatMoney(usage.totals.sales_volume, currency)}`">
          <div v-for="d in usage.series" :key="d.day" class="group relative flex-1">
            <div class="w-full rounded-t-sm bg-brand/80 group-hover:bg-brand" :style="{ height: `${Math.max(2, (d.sales_volume / maxVolume) * 120)}px` }" />
            <span class="pointer-events-none absolute bottom-full left-1/2 z-10 mb-1 hidden -translate-x-1/2 whitespace-nowrap rounded bg-slate-900 px-2 py-1 text-xs text-white group-hover:block">
              {{ new Date(d.day).toLocaleDateString('nl-BE', { day: 'numeric', month: 'short' }) }} · {{ formatMoney(d.sales_volume, currency) }}
            </span>
          </div>
        </div>
      </UiCard>

      <UiCard v-if="plans.length" title="Pakketten" description="Wil je overstappen? Neem contact op met EventOS; we passen je abonnement aan.">
        <div class="grid gap-4 md:grid-cols-3">
          <div v-for="p in plans" :key="p.id" class="rounded-xl border p-4" :class="p.key === entitlements.plan?.key ? 'border-brand ring-2 ring-brand/20' : 'border-slate-200'">
            <div class="flex items-center justify-between">
              <p class="font-semibold">{{ p.name }}</p>
              <UiBadge v-if="p.key === entitlements.plan?.key" tone="brand">Huidig</UiBadge>
            </div>
            <p class="mt-1 text-2xl font-bold">{{ formatMoney(p.price_monthly.amount, p.price_monthly.currency) }}<span class="text-sm font-normal text-slate-500"> / maand</span></p>
            <p v-if="p.transaction_fee_bps" class="text-xs text-slate-500">+ {{ formatBps(p.transaction_fee_bps) }} op de omzet</p>
            <ul class="mt-3 space-y-1 text-sm">
              <li v-for="(name, key) in moduleNames" :key="key" class="flex items-center gap-2" :class="p.modules == null || p.modules.includes(String(key)) ? 'text-slate-700' : 'text-slate-400 line-through'">
                <UiIcon :name="p.modules == null || p.modules.includes(String(key)) ? 'check' : 'x'" :size="14" />{{ name.name }}
              </li>
            </ul>
          </div>
        </div>
      </UiCard>
    </div>
  </div>
</template>
