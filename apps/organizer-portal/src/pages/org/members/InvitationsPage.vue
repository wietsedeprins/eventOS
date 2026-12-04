<script setup lang="ts">
import { ref, watch } from 'vue'
import { errorMessage, formatDate, invitationStatusLabels, roleLabel, useCursorList, type Invitation } from '@eventos/web-core'
import { UiAlert, UiButton, UiCard, UiDataTable, UiEmptyState, UiLoadMore, UiPageHeader, UiStatusBadge, useConfirm, useToast, type TableColumn } from '@eventos/web-ui'
import { api } from '../../../api'
import InviteModal from './InviteModal.vue'
import TeamTabs from './TeamTabs.vue'

const props = defineProps<{ org: string }>()
const toast = useToast()
const { confirm } = useConfirm()
const inviting = ref(false)
const list = useCursorList<Invitation>(api, () => `/organizations/${props.org}/invitations`)
watch(() => props.org, () => list.reload(), { immediate: true })

async function revoke(invitation: Invitation): Promise<void> {
  const { confirmed } = await confirm({ title: 'Uitnodiging intrekken?', message: `De link voor ${invitation.email} werkt daarna niet meer.`, confirmLabel: 'Intrekken', tone: 'danger' })
  if (!confirmed) return
  try {
    await api.delete(`/organizations/${props.org}/invitations/${invitation.id}`)
    toast.success('Uitnodiging ingetrokken.')
    await list.reload()
  } catch (e) {
    toast.error(errorMessage(e))
  }
}

const columns: TableColumn[] = [
  { key: 'email', label: 'E-mailadres' },
  { key: 'role', label: 'Rol', hideOnMobile: true },
  { key: 'status', label: 'Status' },
  { key: 'expires_at', label: 'Geldig tot', hideOnMobile: true },
  { key: 'actions', label: '', align: 'right' },
]
</script>

<template>
  <div>
    <UiPageHeader title="Medewerkers" description="Beheer wie toegang heeft tot je organisatie en met welke rol.">
      <template #actions><UiButton icon="plus" @click="inviting = true">Uitnodigen</UiButton></template>
    </UiPageHeader>
    <TeamTabs :org />
    <UiCard :padded="false">
      <UiAlert v-if="list.error.value" tone="danger" class="m-4">{{ errorMessage(list.error.value) }}</UiAlert>
      <UiDataTable :columns :rows="list.items.value" row-key="id" :loading="list.loading.value" caption="Uitnodigingen">
        <template #cell-role="{ row }">{{ roleLabel(row.role) }}</template>
        <template #cell-status="{ row }"><UiStatusBadge :status="row.status" :labels="invitationStatusLabels" /></template>
        <template #cell-expires_at="{ row }">{{ formatDate(row.expires_at) }}</template>
        <template #cell-actions="{ row }">
          <UiButton v-if="row.status === 'pending'" variant="ghost" size="sm" @click="revoke(row)">Intrekken</UiButton>
        </template>
        <template #empty>
          <UiEmptyState icon="mail" title="Geen uitnodigingen" description="Nodig medewerkers uit via hun e-mailadres." />
        </template>
      </UiDataTable>
      <UiLoadMore :has-more="list.hasMore()" :loading="list.loading.value" @more="list.loadMore()" />
    </UiCard>
    <InviteModal v-model:open="inviting" :org @invited="list.reload()" />
  </div>
</template>
