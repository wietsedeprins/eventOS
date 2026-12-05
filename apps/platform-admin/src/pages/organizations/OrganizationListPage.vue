<script setup lang="ts">
import { reactive, ref, watch } from 'vue'
import { useRouter } from 'vue-router'
import { formatDate, formatNumber, organizationStatusLabels, useCursorList, type Invitation, type Organization, type OrganizationStatus } from '@eventos/web-core'
import { UiAlert, UiButton, UiCard, UiDataTable, UiEmptyState, UiInput, UiLoadMore, UiModal, UiPageHeader, UiSearchInput, UiSelect, useAsync, useToast, type TableColumn } from '@eventos/web-ui'
import { api } from '../../api'
import FilterChips from '../../components/FilterChips.vue'
import StatusBadge from '../../components/StatusBadge.vue'
import { countryOptions } from '../../options'

const router = useRouter()
const toast = useToast()
const search = ref('')
const status = ref<OrganizationStatus | ''>('')

const list = useCursorList<Organization>(api, () => '/admin/organizations', () => ({ search: search.value, status: status.value }))
watch([search, status], () => list.reload(), { immediate: true })

const filters: { value: OrganizationStatus | ''; label: string }[] = [
  { value: '', label: 'Alle' },
  ...(Object.entries(organizationStatusLabels) as [OrganizationStatus, string][]).map(([value, label]) => ({ value, label })),
]

const columns: TableColumn[] = [
  { key: 'name', label: 'Organisatie' },
  { key: 'country', label: 'Land', hideOnMobile: true },
  { key: 'members', label: 'Leden', align: 'right', hideOnMobile: true },
  { key: 'created', label: 'Aangemaakt', hideOnMobile: true },
  { key: 'status', label: 'Status', align: 'right' },
]

const creating = ref(false)
const form = reactive({ name: '', slug: '', country: 'BE', owner_email: '' })
const create = useAsync(async () => {
  const response = await api.post<{ data: Organization; owner_invitation: Invitation }>('/admin/organizations', {
    name: form.name,
    slug: form.slug || null,
    country: form.country,
    owner_email: form.owner_email,
  })
  creating.value = false
  Object.assign(form, { name: '', slug: '', country: 'BE', owner_email: '' })
  toast.success(`${response.data.name} aangemaakt. Uitnodiging verstuurd naar ${response.owner_invitation.email}.`)
  await router.push({ name: 'organization', params: { id: response.data.id } })
})
</script>

<template>
  <div>
    <UiPageHeader title="Organisaties" description="Alle klanten van het platform. Activeer nieuwe organisaties of schort ze op.">
      <template #actions><UiButton icon="plus" @click="creating = true">Nieuwe organisatie</UiButton></template>
    </UiPageHeader>

    <UiCard :padded="false">
      <div class="flex flex-col gap-3 border-b border-slate-100 p-4 lg:flex-row lg:items-center lg:justify-between">
        <FilterChips v-model="status" :options="filters" label="Filter op status" />
        <UiSearchInput v-model="search" placeholder="Zoek op naam of slug" />
      </div>
      <UiAlert v-if="list.error.value" tone="danger" class="m-4">De organisaties konden niet geladen worden.</UiAlert>
      <UiDataTable
        :columns :rows="list.items.value" row-key="id" :loading="list.loading.value" clickable caption="Organisaties"
        @row-click="(row) => router.push({ name: 'organization', params: { id: row.id } })"
      >
        <template #cell-name="{ row }">
          <div class="flex items-center gap-3">
            <span
              class="inline-flex size-8 shrink-0 items-center justify-center overflow-hidden rounded-lg text-xs font-semibold text-white"
              :style="{ backgroundColor: row.branding?.primary_color ?? '#64748B' }"
            >
              <img v-if="row.branding?.logo_url" :src="row.branding.logo_url" alt="" class="size-full bg-white object-contain" />
              <template v-else>{{ row.name.slice(0, 2).toUpperCase() }}</template>
            </span>
            <div class="min-w-0">
              <p class="truncate font-medium text-slate-900">{{ row.name }}</p>
              <p class="truncate text-xs text-slate-500">{{ row.slug }}</p>
            </div>
          </div>
        </template>
        <template #cell-members="{ row }">{{ formatNumber(row.members_count ?? 0) }}</template>
        <template #cell-created="{ row }">{{ formatDate(row.created_at) }}</template>
        <template #cell-status="{ row }"><StatusBadge kind="organization" :status="row.status" /></template>
        <template #empty><UiEmptyState icon="building" title="Geen organisaties gevonden" /></template>
      </UiDataTable>
      <UiLoadMore :has-more="list.hasMore()" :loading="list.loading.value" @more="list.loadMore()" />
    </UiCard>

    <UiModal v-model:open="creating" title="Nieuwe organisatie" description="De eigenaar krijgt een uitnodiging als Organisatiebeheerder.">
      <form id="create-organization" class="space-y-4" novalidate @submit.prevent="create.run()">
        <UiAlert v-if="create.message.value" tone="danger">{{ create.message.value }}</UiAlert>
        <UiInput v-model="form.name" label="Naam" required :error="create.field('name')" />
        <UiInput v-model="form.slug" label="Slug" hint="Optioneel; wordt anders afgeleid van de naam." :error="create.field('slug')" />
        <UiSelect v-model="form.country" label="Land" :options="countryOptions" required :error="create.field('country')" />
        <UiInput v-model="form.owner_email" label="E-mailadres eigenaar" type="email" required :error="create.field('owner_email')" />
      </form>
      <template #footer>
        <UiButton variant="secondary" @click="creating = false">Annuleren</UiButton>
        <UiButton type="submit" form="create-organization" :loading="create.loading.value">Aanmaken en uitnodigen</UiButton>
      </template>
    </UiModal>
  </div>
</template>
