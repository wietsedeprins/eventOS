<script setup lang="ts">
import { computed, reactive, ref, watch } from 'vue'
import { useRoute } from 'vue-router'
import { errorMessage, formatDateTime, formatMoney } from '@eventos/web-core'
import { UiAlert, UiButton, UiCard, UiDataTable, UiInput, UiModal, UiPageHeader, UiStatCard, UiStatusBadge, useAsync, useConfirm, useToast, type TableColumn } from '@eventos/web-ui'
import { api } from '../../api'
import FilterChips from '../../components/FilterChips.vue'
import { invoiceStatusLabels, monthLabel, parseAmount, previousMonth, type InvoiceDraft } from '../../saas'

const route = useRoute()
const toast = useToast()
const { confirm } = useConfirm()
const period = ref(typeof route.query.period === 'string' ? route.query.period : previousMonth())
const organization = ref(typeof route.query.organization === 'string' ? route.query.organization : '')
const status = ref('')
const drafts = ref<InvoiceDraft[]>([])
const totals = ref<{ draft: number; approved: number; count_draft: number; count_approved: number; currency: string } | null>(null)
const loading = ref(false)
const error = ref<string | null>(null)

async function load(): Promise<void> {
  loading.value = true
  try {
    const r = await api.get<{ data: InvoiceDraft[]; meta: { totals: NonNullable<typeof totals.value> } }>('/admin/invoices', {
      period: period.value, status: status.value || undefined, organization: organization.value || undefined,
    })
    drafts.value = r.data
    totals.value = r.meta.totals
    error.value = null
  } catch (e) {
    error.value = errorMessage(e)
  } finally {
    loading.value = false
  }
}
watch([period, status, organization], load, { immediate: true })

const prepare = useAsync(async () => {
  const r = await api.post<{ data: { created: number; updated: number; skipped_approved: number; without_charges: number } }>('/admin/invoices/prepare', { period: period.value })
  toast.success(`${r.data.created} aangemaakt, ${r.data.updated} herberekend, ${r.data.skipped_approved} al goedgekeurd, ${r.data.without_charges} zonder kosten.`)
  await load()
})

// Detail
const selected = ref<InvoiceDraft | null>(null)
async function open(row: InvoiceDraft): Promise<void> {
  try {
    selected.value = (await api.get<{ data: InvoiceDraft }>(`/admin/invoices/${row.id}`)).data
  } catch (e) {
    toast.error(errorMessage(e))
  }
}
function replace(next: InvoiceDraft): void {
  selected.value = next
  void load()
}

const adjustment = reactive({ description: '', amount: '', reason: '' })
const addAdjustment = useAsync(async () => {
  replace((await api.post<{ data: InvoiceDraft }>(`/admin/invoices/${selected.value!.id}/adjustments`, {
    description: adjustment.description, amount: parseAmount(adjustment.amount), reason: adjustment.reason,
  })).data)
  Object.assign(adjustment, { description: '', amount: '', reason: '' })
  toast.success('Correctie toegevoegd.')
})

async function removeAdjustment(line: number): Promise<void> {
  try {
    replace((await api.delete<{ data: InvoiceDraft }>(`/admin/invoices/${selected.value!.id}/adjustments/${line}`)).data)
  } catch (e) {
    toast.error(errorMessage(e))
  }
}

const reference = ref('')
async function approve(): Promise<void> {
  const { confirmed } = await confirm({ title: 'Conceptfactuur goedkeuren?', message: 'Na goedkeuring is de factuur definitief en niet meer te wijzigen.', confirmLabel: 'Goedkeuren' })
  if (!confirmed) return
  try {
    replace((await api.post<{ data: InvoiceDraft }>(`/admin/invoices/${selected.value!.id}/approve`, { external_reference: reference.value || null })).data)
    toast.success('Goedgekeurd.')
  } catch (e) {
    toast.error(errorMessage(e))
  }
}

const voidReason = ref('')
const voidDraft = useAsync(async () => {
  replace((await api.post<{ data: InvoiceDraft }>(`/admin/invoices/${selected.value!.id}/void`, { reason: voidReason.value })).data)
  voidReason.value = ''
  toast.success('Geannuleerd.')
})

const exportUrl = computed(() => `/api/v1/admin/invoices/export?period=${encodeURIComponent(period.value)}`)
const statuses = [{ value: '', label: 'Alle' }, ...Object.entries(invoiceStatusLabels).map(([value, label]) => ({ value, label }))]
const columns: TableColumn[] = [
  { key: 'customer', label: 'Klant' },
  { key: 'generated', label: 'Berekend', hideOnMobile: true },
  { key: 'total', label: 'Totaal (excl. btw)', align: 'right' },
  { key: 'status', label: 'Status', align: 'right' },
]
</script>

<template>
  <div>
    <UiPageHeader title="Facturatievoorbereiding" description="Conceptfacturen per klant en maand: pakket pro rata en transactiekosten. Niets wordt automatisch verstuurd; correcties vragen een reden en worden geaudit.">
      <template #actions>
        <UiButton variant="secondary" icon="upload" :href="exportUrl">CSV-export</UiButton>
        <UiButton icon="activity" :loading="prepare.loading.value" @click="prepare.run()">Maand berekenen</UiButton>
      </template>
    </UiPageHeader>

    <div class="mb-4 flex flex-wrap items-end gap-4">
      <UiInput v-model="period" type="month" label="Maand" class="w-48" />
      <FilterChips v-model="status" :options="statuses" label="Status" />
      <UiButton v-if="organization" size="sm" variant="ghost" icon="x" @click="organization = ''">Filter klant wissen</UiButton>
    </div>
    <UiAlert v-if="prepare.message.value" tone="danger" class="mb-4">{{ prepare.message.value }}</UiAlert>

    <div v-if="totals" class="mb-4 grid gap-4 sm:grid-cols-2">
      <UiStatCard :label="`Concept · ${totals.count_draft}`" :value="formatMoney(totals.draft, totals.currency)" icon="pencil" />
      <UiStatCard :label="`Goedgekeurd · ${totals.count_approved}`" :value="formatMoney(totals.approved, totals.currency)" icon="check" />
    </div>

    <UiCard :title="monthLabel(period)">
      <UiAlert v-if="error" tone="danger">{{ error }}</UiAlert>
      <UiDataTable v-else :columns :rows="drafts" row-key="id" :loading clickable caption="Conceptfacturen" @row-click="open">
        <template #cell-customer="{ row }">{{ row.organization?.name }}</template>
        <template #cell-generated="{ row }">{{ formatDateTime(row.generated_at) }}</template>
        <template #cell-total="{ row }"><span class="tabular-nums">{{ formatMoney(row.total.amount, row.total.currency) }}</span></template>
        <template #cell-status="{ row }"><UiStatusBadge :status="row.status" :labels="invoiceStatusLabels" /></template>
        <template #empty>Nog geen conceptfacturen voor deze maand. Klik op “Maand berekenen”.</template>
      </UiDataTable>
    </UiCard>

    <UiModal :open="selected !== null" size="lg" :title="selected ? `${selected.organization?.name ?? ''} · ${monthLabel(selected.period)}` : ''" @update:open="(v) => { if (!v) selected = null }">
      <div v-if="selected" class="space-y-5">
        <div class="flex items-center justify-between">
          <UiStatusBadge :status="selected.status" :labels="invoiceStatusLabels" />
          <p class="text-xl font-semibold tabular-nums">{{ formatMoney(selected.total.amount, selected.total.currency) }}</p>
        </div>
        <UiAlert v-if="selected.status === 'void'" tone="info">Geannuleerd: {{ selected.void_reason }}</UiAlert>
        <table class="w-full text-sm">
          <thead class="text-left text-xs uppercase text-slate-500"><tr><th class="py-1.5">Omschrijving</th><th class="py-1.5 text-right">Aantal</th><th class="py-1.5 text-right">Bedrag</th><th /></tr></thead>
          <tbody class="divide-y divide-slate-100">
            <tr v-for="l in selected.lines" :key="l.id">
              <td class="py-2">{{ l.description }}<p v-if="l.reason" class="text-xs text-slate-500">Reden: {{ l.reason }}</p></td>
              <td class="py-2 text-right tabular-nums">{{ l.quantity }}</td>
              <td class="py-2 text-right tabular-nums">{{ formatMoney(l.amount, selected.total.currency) }}</td>
              <td class="py-2 text-right"><UiButton v-if="l.kind === 'adjustment' && selected.status === 'draft'" size="sm" variant="ghost" icon="trash" aria-label="Correctie verwijderen" @click="removeAdjustment(l.id)" /></td>
            </tr>
          </tbody>
        </table>

        <template v-if="selected.status === 'draft'">
          <form class="grid gap-3 rounded-xl border border-slate-200 p-4 sm:grid-cols-3" @submit.prevent="addAdjustment.run()">
            <p class="text-sm font-medium sm:col-span-3">Correctie toevoegen</p>
            <UiInput v-model="adjustment.description" label="Omschrijving" required :error="addAdjustment.field('description')" />
            <UiInput v-model="adjustment.amount" label="Bedrag (EUR, negatief = korting)" inputmode="decimal" required :error="addAdjustment.field('amount')" />
            <UiInput v-model="adjustment.reason" label="Reden" required :error="addAdjustment.field('reason')" />
            <UiAlert v-if="addAdjustment.message.value" tone="danger" class="sm:col-span-3">{{ addAdjustment.message.value }}</UiAlert>
            <div class="sm:col-span-3"><UiButton type="submit" size="sm" variant="secondary" :loading="addAdjustment.loading.value">Toevoegen</UiButton></div>
          </form>
          <div class="grid gap-3 sm:grid-cols-2">
            <div class="space-y-2 rounded-xl border border-slate-200 p-4">
              <UiInput v-model="reference" label="Factuurnummer boekhouding (optioneel)" maxlength="64" />
              <UiButton icon="check" @click="approve">Goedkeuren</UiButton>
            </div>
            <form class="space-y-2 rounded-xl border border-slate-200 p-4" @submit.prevent="voidDraft.run()">
              <UiInput v-model="voidReason" label="Reden van annulatie" required :error="voidDraft.field('reason')" />
              <UiButton type="submit" variant="danger" :loading="voidDraft.loading.value">Annuleren</UiButton>
            </form>
          </div>
        </template>
        <p v-else-if="selected.approved_at" class="text-sm text-slate-500">Goedgekeurd op {{ formatDateTime(selected.approved_at) }}<template v-if="selected.external_reference"> · {{ selected.external_reference }}</template></p>
      </div>
    </UiModal>
  </div>
</template>
