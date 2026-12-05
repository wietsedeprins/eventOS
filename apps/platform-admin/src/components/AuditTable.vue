<script setup lang="ts">
import { computed, ref } from 'vue'
import { auditLabel, formatDateTime, formatRelative, type AuditEntry } from '@eventos/web-core'
import { UiDataTable, UiDescriptionList, UiEmptyState, UiModal, type TableColumn } from '@eventos/web-ui'

const props = withDefaults(defineProps<{ entries: AuditEntry[]; loading?: boolean; showOrganization?: boolean }>(), { showOrganization: true })
const selected = ref<AuditEntry | null>(null)
const open = computed({ get: () => selected.value !== null, set: (v) => { if (!v) selected.value = null } })

const columns = computed<TableColumn[]>(() => [
  { key: 'when', label: 'Wanneer' },
  { key: 'action', label: 'Actie' },
  { key: 'actor', label: 'Door', hideOnMobile: true },
  ...(props.showOrganization ? [{ key: 'organization', label: 'Organisatie', hideOnMobile: true }] : []),
  { key: 'ip', label: 'IP', hideOnMobile: true },
])

function actorName(entry: AuditEntry): string {
  return entry.actor.name ?? ({ system: 'Systeem', visitor: 'Bezoeker' } as Record<string, string>)[entry.actor.type] ?? 'Onbekend'
}
</script>

<template>
  <UiDataTable :columns :rows="entries" row-key="id" :loading clickable caption="Auditlog" @row-click="(row) => (selected = row)">
    <template #cell-when="{ row }"><span :title="formatDateTime(row.created_at)" class="whitespace-nowrap">{{ formatRelative(row.created_at) }}</span></template>
    <template #cell-action="{ row }">
      <p class="font-medium text-slate-900">{{ auditLabel(row.action) }}</p>
      <p class="font-mono text-xs text-slate-400">{{ row.action }}</p>
    </template>
    <template #cell-actor="{ row }">
      <RouterLink v-if="row.actor.id && row.actor.type === 'user'" :to="{ name: 'user', params: { id: row.actor.id } }" class="hover:underline" @click.stop>{{ actorName(row) }}</RouterLink>
      <span v-else>{{ actorName(row) }}</span>
    </template>
    <template #cell-organization="{ row }">
      <RouterLink v-if="row.organization" :to="{ name: 'organization', params: { id: row.organization.id } }" class="hover:underline" @click.stop>{{ row.organization.name }}</RouterLink>
      <span v-else class="text-slate-400">Platform</span>
    </template>
    <template #cell-ip="{ row }"><span class="font-mono text-xs">{{ row.ip ?? '—' }}</span></template>
    <template #empty><UiEmptyState icon="activity" title="Geen auditregels" description="Er is nog geen activiteit die aan deze filters voldoet." /></template>
  </UiDataTable>

  <UiModal v-model:open="open" :title="selected ? auditLabel(selected.action) : ''" size="lg">
    <div v-if="selected" class="space-y-4">
      <UiDescriptionList
        :items="[
          { label: 'Tijdstip', value: formatDateTime(selected.created_at) },
          { label: 'Actie', value: selected.action },
          { label: 'Door', value: actorName(selected) },
          { label: 'Organisatie', value: selected.organization?.name ?? 'Platform' },
          { label: 'Onderwerp', value: selected.subject ? `${selected.subject.type} ${selected.subject.id ?? ''}` : null },
          { label: 'IP-adres', value: selected.ip },
          { label: 'Request-ID', value: selected.request_id },
        ]"
      />
      <div>
        <p class="mb-1 text-sm font-medium text-slate-700">Details</p>
        <pre class="max-h-72 overflow-auto rounded-lg bg-slate-50 p-3 text-xs text-slate-700">{{ selected.metadata ? JSON.stringify(selected.metadata, null, 2) : '—' }}</pre>
      </div>
    </div>
  </UiModal>
</template>
