<script setup lang="ts">
import { watch } from 'vue'
import { auditLabel, errorMessage, formatDateTime, useCursorList, type AuditEntry } from '@eventos/web-core'
import { UiAlert, UiCard, UiDataTable, UiLoadMore, UiPageHeader, type TableColumn } from '@eventos/web-ui'
import { api } from '../../api'

const props = defineProps<{ org: string }>()
const list = useCursorList<AuditEntry>(api, () => `/organizations/${props.org}/audit-logs`)
watch(() => props.org, () => list.reload(), { immediate: true })

const columns: TableColumn[] = [
  { key: 'created_at', label: 'Tijdstip' },
  { key: 'actor', label: 'Door' },
  { key: 'action', label: 'Actie' },
  { key: 'details', label: 'Details', hideOnMobile: true },
]

function details(entry: AuditEntry): string {
  if (!entry.metadata) return ''
  return Object.entries(entry.metadata)
    .map(([key, value]) => {
      if (value && typeof value === 'object' && 'from' in value && 'to' in value) {
        const change = value as { from: unknown; to: unknown }
        return `${key}: ${String(change.from ?? '—')} → ${String(change.to ?? '—')}`
      }
      return `${key}: ${typeof value === 'object' ? JSON.stringify(value) : String(value)}`
    })
    .join(' · ')
}
</script>

<template>
  <div>
    <UiPageHeader title="Activiteit" description="Wie deed wat, wanneer. Het auditlog kan niet gewijzigd of gewist worden." />
    <UiCard :padded="false">
      <UiAlert v-if="list.error.value" tone="danger" class="m-4">{{ errorMessage(list.error.value) }}</UiAlert>
      <UiDataTable :columns :rows="list.items.value" row-key="id" :loading="list.loading.value" caption="Auditlog">
        <template #cell-created_at="{ row }"><span class="whitespace-nowrap">{{ formatDateTime(row.created_at) }}</span></template>
        <template #cell-actor="{ row }">{{ row.actor.name ?? (row.actor.type === 'system' ? 'Systeem' : '—') }}</template>
        <template #cell-action="{ row }">{{ auditLabel(row.action) }}</template>
        <template #cell-details="{ row }"><span class="line-clamp-2 max-w-md text-xs text-slate-500">{{ details(row) }}</span></template>
      </UiDataTable>
      <UiLoadMore :has-more="list.hasMore()" :loading="list.loading.value" @more="list.loadMore()" />
    </UiCard>
  </div>
</template>
