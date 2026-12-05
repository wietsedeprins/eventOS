<script setup lang="ts">
import { ref, watch } from 'vue'
import { useRouter } from 'vue-router'
import { brandedAppStatusLabels, errorMessage, formatDateTime, type BrandedApp } from '@eventos/web-core'
import { UiAlert, UiCard, UiDataTable, UiPageHeader, UiStatusBadge, type TableColumn } from '@eventos/web-ui'
import { api } from '../../api'
import FilterChips from '../../components/FilterChips.vue'

const router = useRouter()
const status = ref('')
const rows = ref<BrandedApp[]>([])
const loading = ref(false)
const error = ref<string | null>(null)

watch(status, async () => {
  loading.value = true
  try {
    rows.value = (await api.get<{ data: BrandedApp[] }>('/admin/apps', { status: status.value || undefined })).data
    error.value = null
  } catch (e) {
    error.value = errorMessage(e)
  } finally {
    loading.value = false
  }
}, { immediate: true })

const statuses = [{ value: '', label: 'Alle' }, ...Object.entries(brandedAppStatusLabels).map(([value, label]) => ({ value, label }))]
const columns: TableColumn[] = [
  { key: 'app', label: 'App' },
  { key: 'customer', label: 'Klant', hideOnMobile: true },
  { key: 'ids', label: 'Store-id', hideOnMobile: true },
  { key: 'requested', label: 'Aangevraagd', hideOnMobile: true },
  { key: 'status', label: 'Status', align: 'right' },
]
</script>

<template>
  <div>
    <UiPageHeader title="Branded apps" description="Releasedesk voor apps die klanten onder hun eigen naam publiceren. Aanvragen staan bovenaan." />
    <UiCard>
      <FilterChips v-model="status" :options="statuses" label="Status" class="mb-4" />
      <UiAlert v-if="error" tone="danger">{{ error }}</UiAlert>
      <UiDataTable v-else :columns :rows row-key="id" :loading clickable caption="Branded apps" @row-click="(r) => router.push({ name: 'branded-app', params: { id: r.id } })">
        <template #cell-app="{ row }">
          <div class="flex items-center gap-3">
            <img v-if="row.icon_url" :src="row.icon_url" alt="" class="size-9 rounded-[22%] border border-slate-200 object-cover" />
            <div><p class="font-medium">{{ row.app_name }}</p><p class="font-mono text-xs text-slate-500">{{ row.key }}</p></div>
          </div>
        </template>
        <template #cell-customer="{ row }">{{ row.organization?.name }}<p class="text-xs text-slate-500">{{ row.event?.name ?? 'hele organisatie' }}</p></template>
        <template #cell-ids="{ row }"><span class="font-mono text-xs">{{ row.ios_bundle_id ?? row.android_application_id ?? '—' }}</span></template>
        <template #cell-requested="{ row }">{{ row.requested_at ? formatDateTime(row.requested_at) : '—' }}</template>
        <template #cell-status="{ row }"><UiStatusBadge :status="row.status" :labels="brandedAppStatusLabels" /></template>
        <template #empty>Geen apps.</template>
      </UiDataTable>
    </UiCard>
  </div>
</template>
