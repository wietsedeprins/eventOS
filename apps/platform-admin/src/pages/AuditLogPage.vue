<script setup lang="ts">
import { computed, ref, watch } from 'vue'
import { useRoute, useRouter } from 'vue-router'
import { auditActionLabels, useCursorList, type AuditEntry } from '@eventos/web-core'
import { UiAlert, UiButton, UiCard, UiLoadMore, UiPageHeader, UiSelect } from '@eventos/web-ui'
import { api } from '../api'
import AuditTable from '../components/AuditTable.vue'

const route = useRoute()
const router = useRouter()
const action = ref<string | null>('')
const organization = computed(() => (typeof route.query.organization === 'string' ? route.query.organization : ''))

const list = useCursorList<AuditEntry>(api, () => '/admin/audit-logs', () => ({ action: action.value, organization: organization.value }))
watch([action, organization], () => list.reload(), { immediate: true })

const actionOptions = [
  { value: '', label: 'Alle acties' },
  ...Object.entries(auditActionLabels)
    .map(([value, label]) => ({ value, label }))
    .sort((a, b) => a.label.localeCompare(b.label, 'nl')),
]
const organizationName = computed(() => list.items.value.find((e) => e.organization)?.organization?.name)
</script>

<template>
  <div>
    <UiPageHeader title="Auditlog" description="Append-only logboek van alle gevoelige acties op het platform. Klik een regel voor details.">
      <template #actions>
        <UiButton v-if="organization" variant="secondary" icon="x" @click="router.replace({ query: {} })">
          Filter {{ organizationName ?? 'organisatie' }} wissen
        </UiButton>
      </template>
    </UiPageHeader>

    <UiCard :padded="false">
      <div class="border-b border-slate-100 p-4 sm:max-w-sm">
        <UiSelect v-model="action" label="Actie" :options="actionOptions" />
      </div>
      <UiAlert v-if="list.error.value" tone="danger" class="m-4">De auditlog kon niet geladen worden.</UiAlert>
      <AuditTable :entries="list.items.value" :loading="list.loading.value" :show-organization="!organization" />
      <UiLoadMore :has-more="list.hasMore()" :loading="list.loading.value" @more="list.loadMore()" />
    </UiCard>
  </div>
</template>
