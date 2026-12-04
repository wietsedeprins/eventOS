<script setup lang="ts">
import { computed, ref, watch } from 'vue'
import { useRoute, useRouter } from 'vue-router'
import { eventStatusLabels, formatRange, useCursorList, type EventStatus, type EventSummary } from '@eventos/web-core'
import { UiAlert, UiButton, UiCard, UiDataTable, UiEmptyState, UiLoadMore, UiPageHeader, UiSearchInput, type TableColumn } from '@eventos/web-ui'
import { api } from '../api'
import FilterChips from '../components/FilterChips.vue'
import StatusBadge from '../components/StatusBadge.vue'

const route = useRoute()
const router = useRouter()
const search = ref('')
const status = ref<EventStatus | ''>('')
const organization = computed(() => (typeof route.query.organization === 'string' ? route.query.organization : ''))

const list = useCursorList<EventSummary>(api, () => '/admin/events', () => ({ search: search.value, status: status.value, organization: organization.value }))
watch([search, status, organization], () => list.reload(), { immediate: true })

const filters: { value: EventStatus | ''; label: string }[] = [
  { value: '', label: 'Alle' },
  ...(Object.entries(eventStatusLabels) as [EventStatus, string][]).map(([value, label]) => ({ value, label })),
]

const columns: TableColumn[] = [
  { key: 'name', label: 'Evenement' },
  { key: 'organization', label: 'Organisatie' },
  { key: 'when', label: 'Wanneer', hideOnMobile: true },
  { key: 'where', label: 'Locatie', hideOnMobile: true },
  { key: 'status', label: 'Status', align: 'right' },
]

const organizationName = computed(() => list.items.value[0]?.organization?.name)
</script>

<template>
  <div>
    <UiPageHeader title="Evenementen" description="Alle evenementen van alle organisaties (alleen lezen).">
      <template #actions>
        <UiButton v-if="organization" variant="secondary" icon="x" @click="router.replace({ query: {} })">
          Filter {{ organizationName ?? 'organisatie' }} wissen
        </UiButton>
      </template>
    </UiPageHeader>

    <UiCard :padded="false">
      <div class="flex flex-col gap-3 border-b border-slate-100 p-4 lg:flex-row lg:items-center lg:justify-between">
        <FilterChips v-model="status" :options="filters" label="Filter op status" />
        <UiSearchInput v-model="search" placeholder="Zoek op naam of stad" />
      </div>
      <UiAlert v-if="list.error.value" tone="danger" class="m-4">De evenementen konden niet geladen worden.</UiAlert>
      <UiDataTable :columns :rows="list.items.value" row-key="id" :loading="list.loading.value" caption="Evenementen">
        <template #cell-name="{ row }">
          <p class="font-medium text-slate-900">{{ row.name }}</p>
          <p class="text-xs text-slate-500 md:hidden">{{ formatRange(row.starts_at, row.ends_at, row.timezone) }}</p>
        </template>
        <template #cell-organization="{ row }">
          <RouterLink v-if="row.organization" :to="{ name: 'organization', params: { id: row.organization.id } }" class="hover:underline">{{ row.organization.name }}</RouterLink>
        </template>
        <template #cell-when="{ row }">{{ formatRange(row.starts_at, row.ends_at, row.timezone) }}</template>
        <template #cell-where="{ row }">{{ [row.location.venue, row.location.city].filter(Boolean).join(', ') || '—' }}</template>
        <template #cell-status="{ row }"><StatusBadge kind="event" :status="row.status" /></template>
        <template #empty><UiEmptyState icon="calendar" title="Geen evenementen gevonden" /></template>
      </UiDataTable>
      <UiLoadMore :has-more="list.hasMore()" :loading="list.loading.value" @more="list.loadMore()" />
    </UiCard>
  </div>
</template>
