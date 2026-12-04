<script setup lang="ts">
import { ref, watch } from 'vue'
import { useRouter } from 'vue-router'
import { eventStatusLabels, formatRange, Permission, useCursorList, type EventStatus, type EventSummary } from '@eventos/web-core'
import { UiAlert, UiButton, UiCard, UiDataTable, UiEmptyState, UiLoadMore, UiPageHeader, UiSearchInput, type TableColumn } from '@eventos/web-ui'
import { api } from '../../../api'
import EventStatusBadge from '../../../components/EventStatusBadge.vue'
import { can } from '../../../organizations'

const props = defineProps<{ org: string }>()
const router = useRouter()
const search = ref('')
const status = ref<EventStatus | '' | 'all'>('')

const list = useCursorList<EventSummary>(api, () => `/organizations/${props.org}/events`, () => ({
  search: search.value,
  status: status.value === '' || status.value === 'all' ? undefined : status.value,
  include_archived: status.value === 'all',
}))
watch([search, status], () => list.reload(), { immediate: true })

const filters: { value: EventStatus | '' | 'all'; label: string }[] = [
  { value: '', label: 'Actueel' },
  { value: 'draft', label: eventStatusLabels.draft },
  { value: 'published', label: eventStatusLabels.published },
  { value: 'live', label: eventStatusLabels.live },
  { value: 'closed', label: eventStatusLabels.closed },
  { value: 'archived', label: eventStatusLabels.archived },
  { value: 'all', label: 'Alles' },
]

const columns: TableColumn[] = [
  { key: 'name', label: 'Evenement' },
  { key: 'when', label: 'Wanneer', hideOnMobile: true },
  { key: 'where', label: 'Locatie', hideOnMobile: true },
  { key: 'status', label: 'Status', align: 'right' },
]
</script>

<template>
  <div>
    <UiPageHeader title="Evenementen" description="Al je edities, seizoenen en losse evenementen.">
      <template #actions>
        <UiButton v-if="can(Permission.EventsCreate)" icon="plus" :to="{ name: 'event-create', params: { org } }">Nieuw evenement</UiButton>
      </template>
    </UiPageHeader>

    <UiCard :padded="false">
      <div class="flex flex-col gap-3 border-b border-slate-100 p-4 lg:flex-row lg:items-center lg:justify-between">
        <div class="flex flex-wrap gap-1" role="group" aria-label="Filter op status">
          <button
            v-for="filter in filters"
            :key="filter.value"
            type="button"
            class="rounded-full px-3 py-1 text-sm font-medium"
            :class="status === filter.value ? 'bg-brand text-brand-contrast' : 'text-slate-600 hover:bg-slate-100'"
            :aria-pressed="status === filter.value"
            @click="status = filter.value"
          >
            {{ filter.label }}
          </button>
        </div>
        <UiSearchInput v-model="search" placeholder="Zoek op naam, locatie of stad" />
      </div>
      <UiAlert v-if="list.error.value" tone="danger" class="m-4">De evenementen konden niet geladen worden.</UiAlert>
      <UiDataTable
        :columns
        :rows="list.items.value"
        row-key="id"
        :loading="list.loading.value"
        clickable
        caption="Evenementen"
        @row-click="(row) => router.push({ name: 'event', params: { org, event: row.id } })"
      >
        <template #cell-name="{ row }">
          <p class="font-medium text-slate-900">{{ row.name }}</p>
          <p class="text-xs text-slate-500 md:hidden">{{ formatRange(row.starts_at, row.ends_at, row.timezone) }}</p>
        </template>
        <template #cell-when="{ row }">{{ formatRange(row.starts_at, row.ends_at, row.timezone) }}</template>
        <template #cell-where="{ row }">{{ [row.location.venue, row.location.city].filter(Boolean).join(', ') || '—' }}</template>
        <template #cell-status="{ row }"><EventStatusBadge :status="row.status" /></template>
        <template #empty>
          <UiEmptyState icon="calendar" title="Geen evenementen gevonden" :description="search ? 'Probeer een andere zoekterm.' : 'Er zijn nog geen evenementen in deze lijst.'" />
        </template>
      </UiDataTable>
      <UiLoadMore :has-more="list.hasMore()" :loading="list.loading.value" @more="list.loadMore()" />
    </UiCard>
  </div>
</template>
