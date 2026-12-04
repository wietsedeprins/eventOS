<script setup lang="ts">
import { computed, onMounted, ref, watch } from 'vue'
import { useRouter } from 'vue-router'
import { formatDate, formatMoney, subscriptionStatusLabels, useCursorList, type Plan, type Subscription } from '@eventos/web-core'
import { UiAlert, UiCard, UiDataTable, UiEmptyState, UiLoadMore, UiPageHeader, UiSelect, type TableColumn } from '@eventos/web-ui'
import { api } from '../api'
import StatusBadge from '../components/StatusBadge.vue'

const router = useRouter()
const plan = ref<string | null>('')
const status = ref<string | null>('')
const plans = ref<Plan[]>([])

onMounted(async () => {
  plans.value = (await api.get<{ data: Plan[] }>('/admin/plans').catch(() => ({ data: [] }))).data
})

const list = useCursorList<Subscription>(api, () => '/admin/subscriptions', () => ({ plan: plan.value, status: status.value }))
watch([plan, status], () => list.reload(), { immediate: true })

const planOptions = computed(() => [{ value: '', label: 'Alle plannen' }, ...plans.value.map((p) => ({ value: p.key, label: p.name }))])
const statusOptions = [{ value: '', label: 'Alle statussen' }, ...Object.entries(subscriptionStatusLabels).map(([value, label]) => ({ value, label }))]

const columns: TableColumn[] = [
  { key: 'organization', label: 'Organisatie' },
  { key: 'plan', label: 'Plan' },
  { key: 'price', label: 'Prijs / maand', align: 'right', hideOnMobile: true },
  { key: 'since', label: 'Sinds', hideOnMobile: true },
  { key: 'status', label: 'Status', align: 'right' },
]
</script>

<template>
  <div>
    <UiPageHeader title="Abonnementen" description="Lopende abonnementen van alle organisaties. Wijzig een plan via de organisatie." />

    <UiCard :padded="false">
      <div class="grid gap-3 border-b border-slate-100 p-4 sm:grid-cols-2 lg:max-w-xl">
        <UiSelect v-model="plan" label="Plan" :options="planOptions" />
        <UiSelect v-model="status" label="Status" :options="statusOptions" />
      </div>
      <UiAlert v-if="list.error.value" tone="danger" class="m-4">De abonnementen konden niet geladen worden.</UiAlert>
      <UiDataTable
        :columns :rows="list.items.value" row-key="id" :loading="list.loading.value" clickable caption="Abonnementen"
        @row-click="(row) => row.organization && router.push({ name: 'organization', params: { id: row.organization.id } })"
      >
        <template #cell-organization="{ row }">
          <p class="font-medium text-slate-900">{{ row.organization?.name ?? '—' }}</p>
          <StatusBadge v-if="row.organization && row.organization.status !== 'active'" kind="organization" :status="row.organization.status" />
        </template>
        <template #cell-plan="{ row }">{{ row.plan.name }}</template>
        <template #cell-price="{ row }"><span class="tabular-nums">{{ formatMoney(row.plan.price_monthly.amount, row.plan.price_monthly.currency) }}</span></template>
        <template #cell-since="{ row }">{{ formatDate(row.started_at) }}</template>
        <template #cell-status="{ row }"><StatusBadge kind="subscription" :status="row.status" /></template>
        <template #empty><UiEmptyState icon="card" title="Geen abonnementen gevonden" /></template>
      </UiDataTable>
      <UiLoadMore :has-more="list.hasMore()" :loading="list.loading.value" @more="list.loadMore()" />
    </UiCard>
  </div>
</template>
