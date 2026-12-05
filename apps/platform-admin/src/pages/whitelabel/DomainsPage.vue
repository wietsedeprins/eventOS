<script setup lang="ts">
import { ref, watch } from 'vue'
import { domainPurposeLabels, domainStatusLabels, errorMessage, formatDateTime, type CustomDomain } from '@eventos/web-core'
import { UiAlert, UiButton, UiCard, UiDataTable, UiInput, UiModal, UiPageHeader, UiSearchInput, UiStatusBadge, useAsync, useToast, type TableColumn } from '@eventos/web-ui'
import { api } from '../../api'
import FilterChips from '../../components/FilterChips.vue'

const toast = useToast()
const search = ref('')
const status = ref('')
const rows = ref<CustomDomain[]>([])
const loading = ref(false)
const error = ref<string | null>(null)

async function load(): Promise<void> {
  loading.value = true
  try {
    rows.value = (await api.get<{ data: CustomDomain[] }>('/admin/domains', { search: search.value || undefined, status: status.value || undefined })).data
    error.value = null
  } catch (e) {
    error.value = errorMessage(e)
  } finally {
    loading.value = false
  }
}
watch([search, status], load, { immediate: true })

const target = ref<CustomDomain | null>(null)
const reason = ref('')
const disable = useAsync(async () => {
  await api.post(`/admin/domains/${target.value!.id}/disable`, { reason: reason.value })
  toast.success(`${target.value!.hostname} uitgeschakeld.`)
  target.value = null
  reason.value = ''
  await load()
})

async function enable(d: CustomDomain): Promise<void> {
  try {
    await api.post(`/admin/domains/${d.id}/enable`)
    toast.success(`${d.hostname} toegelaten; de klant moet opnieuw verifiëren.`)
    await load()
  } catch (e) {
    toast.error(errorMessage(e))
  }
}

const statuses = [{ value: '', label: 'Alle' }, ...Object.entries(domainStatusLabels).map(([value, label]) => ({ value, label }))]
const columns: TableColumn[] = [
  { key: 'hostname', label: 'Domeinnaam' },
  { key: 'customer', label: 'Klant', hideOnMobile: true },
  { key: 'purpose', label: 'Gebruik', hideOnMobile: true },
  { key: 'status', label: 'Status' },
  { key: 'actions', label: '', align: 'right' },
]
</script>

<template>
  <div>
    <UiPageHeader title="Domeinnamen" description="Eigen domeinen van klanten. Schakel een domein uit bij misbruik: het stopt meteen met werken en krijgt geen certificaat meer." />
    <UiCard>
      <div class="mb-4 flex flex-col gap-3 lg:flex-row lg:items-center lg:justify-between">
        <UiSearchInput v-model="search" placeholder="Zoek domeinnaam" class="lg:w-72" />
        <FilterChips v-model="status" :options="statuses" label="Status" />
      </div>
      <UiAlert v-if="error" tone="danger">{{ error }}</UiAlert>
      <UiDataTable v-else :columns :rows row-key="id" :loading caption="Domeinnamen">
        <template #cell-hostname="{ row }"><span class="font-mono text-sm">{{ row.hostname }}</span><p v-if="row.verified_at" class="text-xs text-slate-500">geverifieerd {{ formatDateTime(row.verified_at) }}</p></template>
        <template #cell-customer="{ row }"><RouterLink v-if="row.organization" :to="{ name: 'customer', params: { id: row.organization.id } }" class="hover:underline">{{ row.organization.name }}</RouterLink></template>
        <template #cell-purpose="{ row }">{{ domainPurposeLabels[row.purpose] }}</template>
        <template #cell-status="{ row }"><UiStatusBadge :status="row.status" :labels="domainStatusLabels" /><p v-if="row.disabled_reason" class="text-xs text-slate-500">{{ row.disabled_reason }}</p></template>
        <template #cell-actions="{ row }">
          <UiButton v-if="row.status === 'disabled'" size="sm" variant="secondary" @click="enable(row)">Toelaten</UiButton>
          <UiButton v-else size="sm" variant="ghost" @click="target = row">Uitschakelen</UiButton>
        </template>
        <template #empty>Geen domeinnamen.</template>
      </UiDataTable>
    </UiCard>

    <UiModal :open="target !== null" :title="`${target?.hostname ?? ''} uitschakelen`" description="De klant ziet de reden in het portaal." @update:open="(v) => { if (!v) target = null }">
      <form id="disable-domain" @submit.prevent="disable.run()">
        <UiInput v-model="reason" label="Reden" required maxlength="255" :error="disable.field('reason')" />
      </form>
      <template #footer>
        <UiButton variant="secondary" @click="target = null">Annuleren</UiButton>
        <UiButton type="submit" form="disable-domain" variant="danger" :loading="disable.loading.value">Uitschakelen</UiButton>
      </template>
    </UiModal>
  </div>
</template>
