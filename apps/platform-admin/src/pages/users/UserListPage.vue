<script setup lang="ts">
import { ref, watch } from 'vue'
import { useRouter } from 'vue-router'
import { formatDate, formatRelative, useCursorList, type User } from '@eventos/web-core'
import { UiAlert, UiAvatar, UiBadge, UiCard, UiDataTable, UiEmptyState, UiLoadMore, UiPageHeader, UiSearchInput, type TableColumn } from '@eventos/web-ui'
import { api } from '../../api'
import FilterChips from '../../components/FilterChips.vue'
import StatusBadge from '../../components/StatusBadge.vue'

type Filter = '' | 'active' | 'disabled' | 'admins'

const router = useRouter()
const search = ref('')
const filter = ref<Filter>('')

const list = useCursorList<User>(api, () => '/admin/users', () => ({
  search: search.value,
  status: filter.value === 'active' || filter.value === 'disabled' ? filter.value : undefined,
  platform_admin: filter.value === 'admins' ? true : undefined,
}))
watch([search, filter], () => list.reload(), { immediate: true })

const filters: { value: Filter; label: string }[] = [
  { value: '', label: 'Alle' },
  { value: 'active', label: 'Actief' },
  { value: 'disabled', label: 'Gedeactiveerd' },
  { value: 'admins', label: 'Platformbeheerders' },
]

const columns: TableColumn[] = [
  { key: 'name', label: 'Gebruiker' },
  { key: 'last_login', label: 'Laatst aangemeld', hideOnMobile: true },
  { key: 'created', label: 'Geregistreerd', hideOnMobile: true },
  { key: 'status', label: 'Status', align: 'right' },
]
</script>

<template>
  <div>
    <UiPageHeader title="Gebruikers" description="Alle accounts op het platform, over organisaties heen." />

    <UiCard :padded="false">
      <div class="flex flex-col gap-3 border-b border-slate-100 p-4 lg:flex-row lg:items-center lg:justify-between">
        <FilterChips v-model="filter" :options="filters" label="Filter gebruikers" />
        <UiSearchInput v-model="search" placeholder="Zoek op naam of e-mail" />
      </div>
      <UiAlert v-if="list.error.value" tone="danger" class="m-4">De gebruikers konden niet geladen worden.</UiAlert>
      <UiDataTable
        :columns :rows="list.items.value" row-key="id" :loading="list.loading.value" clickable caption="Gebruikers"
        @row-click="(row) => router.push({ name: 'user', params: { id: row.id } })"
      >
        <template #cell-name="{ row }">
          <div class="flex items-center gap-3">
            <UiAvatar :name="row.name" size="sm" />
            <div class="min-w-0">
              <p class="flex items-center gap-2 truncate font-medium text-slate-900">
                {{ row.name }}
                <UiBadge v-if="row.is_platform_admin" tone="info">Platformbeheerder</UiBadge>
              </p>
              <p class="truncate text-xs text-slate-500">{{ row.email }}</p>
            </div>
          </div>
        </template>
        <template #cell-last_login="{ row }">{{ row.last_login_at ? formatRelative(row.last_login_at) : 'Nooit' }}</template>
        <template #cell-created="{ row }">{{ formatDate(row.created_at) }}</template>
        <template #cell-status="{ row }"><StatusBadge kind="user" :status="row.status" /></template>
        <template #empty><UiEmptyState icon="users" title="Geen gebruikers gevonden" /></template>
      </UiDataTable>
      <UiLoadMore :has-more="list.hasMore()" :loading="list.loading.value" @more="list.loadMore()" />
    </UiCard>
  </div>
</template>
