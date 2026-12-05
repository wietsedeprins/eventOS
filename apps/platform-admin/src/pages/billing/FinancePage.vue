<script setup lang="ts">
import { computed, onMounted, ref } from 'vue'
import { errorMessage, formatMoney, formatNumber } from '@eventos/web-core'
import { UiAlert, UiCard, UiPageHeader, UiSpinner, UiStatCard } from '@eventos/web-ui'
import { api } from '../../api'
import { monthLabel, type FinanceOverview } from '../../saas'

const data = ref<FinanceOverview | null>(null)
const error = ref<string | null>(null)

onMounted(async () => {
  try {
    data.value = (await api.get<{ data: FinanceOverview }>('/admin/finance')).data
  } catch (e) {
    error.value = errorMessage(e)
  }
})

const maxVolume = computed(() => Math.max(1, ...(data.value?.months.map((m) => m.pos_volume) ?? [0])))
</script>

<template>
  <div>
    <UiPageHeader title="Financiën" description="Terugkerende omzet van EventOS, verwerkt volume bij klanten en de stand van de facturatievoorbereiding." />
    <UiAlert v-if="error" tone="danger">{{ error }}</UiAlert>
    <div v-else-if="!data" class="flex justify-center py-20 text-slate-400"><UiSpinner :size="28" /></div>
    <div v-else class="space-y-6">
      <div class="grid gap-4 sm:grid-cols-2 lg:grid-cols-4">
        <UiStatCard label="MRR" :value="formatMoney(data.recurring.mrr, data.currency)" hint="Actieve en achterstallige abonnementen" icon="chart" />
        <UiStatCard label="ARR" :value="formatMoney(data.recurring.arr, data.currency)" icon="activity" />
        <UiStatCard label="Achterstallig (MRR)" :value="formatMoney(data.recurring.past_due_mrr, data.currency)" icon="alert" />
        <UiStatCard label="In proefperiode (MRR)" :value="formatMoney(data.recurring.trial_mrr, data.currency)" icon="clock" />
      </div>

      <UiCard title="Per maand" description="Kassavolume van alle klanten (netto) en de facturatie die EventOS daarvoor voorbereidde.">
        <div class="overflow-x-auto">
          <table class="w-full text-sm">
            <caption class="sr-only">Volume en facturatie per maand</caption>
            <thead class="text-left text-xs uppercase text-slate-500">
              <tr><th class="py-2 pr-4">Maand</th><th class="py-2 pr-4">Kassavolume</th><th class="py-2 pr-4 text-right">Opwaarderingen</th><th class="py-2 pr-4 text-right">Verkopen</th><th class="py-2 pr-4 text-right">Concept</th><th class="py-2 text-right">Goedgekeurd</th></tr>
            </thead>
            <tbody class="divide-y divide-slate-100">
              <tr v-for="m in data.months" :key="m.month">
                <td class="py-2 pr-4 whitespace-nowrap">{{ monthLabel(m.month) }}</td>
                <td class="py-2 pr-4">
                  <div class="flex items-center gap-2">
                    <div class="h-2 w-32 overflow-hidden rounded-full bg-slate-100"><div class="h-full rounded-full bg-brand" :style="{ width: `${(m.pos_volume / maxVolume) * 100}%` }" /></div>
                    <span class="tabular-nums">{{ formatMoney(m.pos_volume, data.currency) }}</span>
                  </div>
                </td>
                <td class="py-2 pr-4 text-right tabular-nums">{{ formatMoney(m.topup_volume, data.currency) }}</td>
                <td class="py-2 pr-4 text-right tabular-nums">{{ formatNumber(m.sales_count) }}</td>
                <td class="py-2 pr-4 text-right tabular-nums text-slate-500">{{ formatMoney(m.billing_draft, data.currency) }}</td>
                <td class="py-2 text-right tabular-nums font-medium">{{ formatMoney(m.billing_approved, data.currency) }}</td>
              </tr>
            </tbody>
          </table>
        </div>
      </UiCard>

      <div class="grid gap-6 lg:grid-cols-2">
        <UiCard title="Grootste klanten (30 dagen)">
          <ol class="divide-y divide-slate-100 text-sm">
            <li v-for="(c, i) in data.top_customers_30d" :key="c.id" class="flex items-center justify-between py-2">
              <RouterLink :to="{ name: 'customer', params: { id: c.id } }" class="hover:underline"><span class="mr-2 text-slate-400">{{ i + 1 }}.</span>{{ c.name }}</RouterLink>
              <span class="tabular-nums">{{ formatMoney(c.pos_volume, data.currency) }}</span>
            </li>
            <li v-if="!data.top_customers_30d.length" class="py-2 text-slate-500">Nog geen gebruiksgegevens.</li>
          </ol>
        </UiCard>
        <UiCard title="Open facturatie">
          <p class="text-3xl font-semibold tabular-nums">{{ formatMoney(data.billing_open.total, data.currency) }}</p>
          <p class="text-sm text-slate-500">{{ data.billing_open.drafts }} conceptfacturen wachten op controle.</p>
          <template #footer><RouterLink :to="{ name: 'invoices' }" class="text-sm font-medium text-brand hover:underline">Naar facturatievoorbereiding →</RouterLink></template>
        </UiCard>
      </div>
    </div>
  </div>
</template>
