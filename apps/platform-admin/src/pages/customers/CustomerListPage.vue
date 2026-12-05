<script setup lang="ts">
import { onMounted, ref, watch } from 'vue'
import { useRouter } from 'vue-router'
import { customerStatusLabels, errorMessage, formatDate, formatMoney, formatNumber } from '@eventos/web-core'
import { UiAlert, UiButton, UiCard, UiDataTable, UiPageHeader, UiSearchInput, UiStatusBadge, type TableColumn } from '@eventos/web-ui'
import { api } from '../../api'
import FilterChips from '../../components/FilterChips.vue'
import type { CustomerRow } from '../../saas'

const router = useRouter()
const search = ref('')
const status = ref('')
const sort = ref<'created_at' | 'name' | 'mrr' | 'volume_30d'>('created_at')
const page = ref(1)
const rows = ref<CustomerRow[]>([])
const meta = ref<{ current_page: number; last_page: number; total: number; status_counts: Record<string, number> } | null>(null)
const loading = ref(false)
const error = ref<string | null>(null)

async function load(): Promise<void> {
  loading.value = true
  try {
    const response = await api.get<{ data: CustomerRow[]; meta: NonNullable<typeof meta.value> }>('/admin/customers', {
      search: search.value || undefined, status: status.value || undefined, sort: sort.value, page: page.value, limit: 50,
    })
    rows.value = response.data
    meta.value = response.meta
    error.value = null
  } catch (e) {
    error.value = errorMessage(e)
  } finally {
    loading.value = false
  }
}
watch([search, status, sort], () => { page.value = 1; void load() })
watch(page, load)
onMounted(load)

const filters = [{ value: '', label: 'Alle' }, ...Object.entries(customerStatusLabels).filter(([k]) => k !== 'pending').map(([value, label]) => ({ value, label }))]
const sorts = [
  { value: 'created_at' as const, label: 'Nieuwste' },
  { value: 'name' as const, label: 'Naam' },
  { value: 'mrr' as const, label: 'MRR' },
  { value: 'volume_30d' as const, label: 'Omzet 30 d' },
]
const columns: TableColumn[] = [
  { key: 'name', label: 'Klant' },
  { key: 'plan', label: 'Pakket', hideOnMobile: true },
  { key: 'usage', label: 'Gebruik', hideOnMobile: true },
  { key: 'mrr', label: 'MRR', align: 'right' },
  { key: 'volume', label: 'Omzet 30 d', align: 'right', hideOnMobile: true },
  { key: 'status', label: 'Status', align: 'right' },
]
</script>

<template>
  <div>
    <UiPageHeader title="Klanten" description="Alle klanten met hun pakket, gebruik en commerciële status." />

    <div v-if="meta" class="mb-4 grid grid-cols-2 gap-3 sm:grid-cols-4 lg:grid-cols-7">
      <button v-for="(label, key) in customerStatusLabels" v-show="key !== 'pending'" :key="key" type="button" class="rounded-xl border bg-white p-3 text-left" :class="status === key ? 'border-brand ring-2 ring-brand/20' : 'border-slate-200'" @click="status = status === key ? '' : String(key)">
        <p class="text-xs text-slate-500">{{ label }}</p>
        <p class="text-xl font-semibold tabular-nums">{{ meta.status_counts[key] ?? 0 }}</p>
      </button>
    </div>

    <UiCard>
      <div class="mb-4 flex flex-col gap-3 lg:flex-row lg:items-center lg:justify-between">
        <UiSearchInput v-model="search" placeholder="Zoek op naam, slug of juridische naam" class="lg:w-80" />
        <div class="flex flex-wrap gap-4">
          <FilterChips v-model="status" :options="filters" label="Status" />
          <FilterChips v-model="sort" :options="sorts" label="Sorteren" />
        </div>
      </div>
      <UiAlert v-if="error" tone="danger">{{ error }}</UiAlert>
      <UiDataTable v-else :columns :rows row-key="id" :loading clickable caption="Klanten" @row-click="(r) => router.push({ name: 'customer', params: { id: r.id } })">
        <template #cell-name="{ row }">
          <p class="font-medium text-slate-900">{{ row.name }}</p>
          <p class="text-xs text-slate-500">{{ row.slug }} · {{ row.country }} · sinds {{ formatDate(row.created_at) }}</p>
        </template>
        <template #cell-plan="{ row }">{{ row.plan?.name ?? '—' }}<p v-if="row.trial_ends_at" class="text-xs text-slate-500">proef tot {{ formatDate(row.trial_ends_at) }}</p></template>
        <template #cell-usage="{ row }"><span class="text-sm text-slate-600">{{ row.usage.members }} leden · {{ row.usage.events }} ev. ({{ row.usage.events_live }} live)</span></template>
        <template #cell-mrr="{ row }"><span class="tabular-nums">{{ formatMoney(row.mrr.amount, row.mrr.currency) }}</span></template>
        <template #cell-volume="{ row }"><span class="tabular-nums">{{ formatMoney(row.volume_30d.amount, row.volume_30d.currency) }}</span></template>
        <template #cell-status="{ row }"><UiStatusBadge :status="row.customer_status" :labels="customerStatusLabels" /></template>
      </UiDataTable>
      <div v-if="meta && meta.last_page > 1" class="mt-4 flex items-center justify-between text-sm text-slate-600">
        <span>{{ formatNumber(meta.total) }} klanten · pagina {{ meta.current_page }} van {{ meta.last_page }}</span>
        <div class="flex gap-2">
          <UiButton size="sm" variant="secondary" :disabled="page <= 1" @click="page--">Vorige</UiButton>
          <UiButton size="sm" variant="secondary" :disabled="page >= meta.last_page" @click="page++">Volgende</UiButton>
        </div>
      </div>
    </UiCard>
  </div>
</template>
