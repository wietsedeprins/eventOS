<script setup lang="ts">
import { computed, ref, watch } from 'vue'
import { errorMessage, formatDate, membershipStatusLabels, Permission, roleLabel, useCursorList, type Member } from '@eventos/web-core'
import { UiAlert, UiAvatar, UiBadge, UiButton, UiCard, UiDataTable, UiLoadMore, UiPageHeader, UiStatusBadge, useConfirm, useToast, type TableColumn } from '@eventos/web-ui'
import { api, session } from '../../../api'
import { can, loadOrganizations } from '../../../organizations'
import InviteModal from './InviteModal.vue'
import TeamTabs from './TeamTabs.vue'

const props = defineProps<{ org: string }>()
const toast = useToast()
const { confirm } = useConfirm()
const inviting = ref(false)

const list = useCursorList<Member>(api, () => `/organizations/${props.org}/members`)
watch(() => props.org, () => list.reload(), { immediate: true })

const roles = ['organization_admin', 'event_manager', 'staff']
const canUpdate = computed(() => can(Permission.MembersUpdate))
const canRemove = computed(() => can(Permission.MembersRemove))
const me = computed(() => session.user.value?.id)

async function update(member: Member, changes: { role?: string; status?: string }, message: string): Promise<void> {
  try {
    await api.patch(`/organizations/${props.org}/members/${member.id}`, changes)
    toast.success(message)
    await list.reload()
    if (member.user.id === me.value) await loadOrganizations(true)
  } catch (e) {
    toast.error(errorMessage(e))
    await list.reload()
  }
}

async function toggleStatus(member: Member): Promise<void> {
  const suspend = member.status === 'active'
  if (suspend) {
    const { confirmed } = await confirm({
      title: 'Toegang blokkeren?',
      message: `${member.user.name} kan deze organisatie niet meer gebruiken tot je de toegang herstelt.`,
      confirmLabel: 'Blokkeren',
      tone: 'danger',
    })
    if (!confirmed) return
  }
  await update(member, { status: suspend ? 'suspended' : 'active' }, suspend ? 'Toegang geblokkeerd.' : 'Toegang hersteld.')
}

async function remove(member: Member): Promise<void> {
  const { confirmed } = await confirm({
    title: 'Uit de organisatie verwijderen?',
    message: `${member.user.name} verliest de toegang tot de organisatie en alle evenementen.`,
    confirmLabel: 'Verwijderen',
    tone: 'danger',
  })
  if (!confirmed) return
  try {
    await api.delete(`/organizations/${props.org}/members/${member.id}`)
    toast.success('Lid verwijderd.')
    await list.reload()
  } catch (e) {
    toast.error(errorMessage(e))
  }
}

const columns: TableColumn[] = [
  { key: 'user', label: 'Naam' },
  { key: 'role', label: 'Rol' },
  { key: 'status', label: 'Status', hideOnMobile: true },
  { key: 'joined_at', label: 'Lid sinds', hideOnMobile: true },
  { key: 'actions', label: '', align: 'right' },
]
</script>

<template>
  <div>
    <UiPageHeader title="Medewerkers" description="Beheer wie toegang heeft tot je organisatie en met welke rol.">
      <template #actions>
        <UiButton v-if="can(Permission.MembersInvite)" icon="plus" @click="inviting = true">Uitnodigen</UiButton>
      </template>
    </UiPageHeader>
    <TeamTabs :org />

    <UiCard :padded="false">
      <UiAlert v-if="list.error.value" tone="danger" class="m-4">{{ errorMessage(list.error.value) }}</UiAlert>
      <UiDataTable :columns :rows="list.items.value" row-key="id" :loading="list.loading.value" caption="Leden">
        <template #cell-user="{ row }">
          <div class="flex items-center gap-3">
            <UiAvatar :name="row.user.name" size="sm" />
            <div class="min-w-0">
              <p class="font-medium text-slate-900">
                {{ row.user.name }} <UiBadge v-if="row.user.id === me" tone="brand">jij</UiBadge>
              </p>
              <p class="truncate text-xs text-slate-500">{{ row.user.email }}</p>
            </div>
          </div>
        </template>
        <template #cell-role="{ row }">
          <select
            v-if="canUpdate"
            :value="row.role"
            class="rounded-lg border border-slate-300 bg-white py-1.5 pr-8 pl-2 text-sm"
            :aria-label="`Rol van ${row.user.name}`"
            @change="update(row, { role: ($event.target as HTMLSelectElement).value }, 'Rol gewijzigd.')"
          >
            <option v-for="role in roles" :key="role" :value="role">{{ roleLabel(role) }}</option>
          </select>
          <span v-else>{{ roleLabel(row.role) }}</span>
        </template>
        <template #cell-status="{ row }"><UiStatusBadge :status="row.status" :labels="membershipStatusLabels" /></template>
        <template #cell-joined_at="{ row }">{{ formatDate(row.joined_at) }}</template>
        <template #cell-actions="{ row }">
          <div class="flex justify-end gap-1">
            <UiButton v-if="canUpdate && row.user.id !== me" variant="ghost" size="sm" @click="toggleStatus(row)">
              {{ row.status === 'active' ? 'Blokkeren' : 'Herstellen' }}
            </UiButton>
            <UiButton v-if="canRemove && row.user.id !== me" variant="ghost" size="sm" icon="trash" :aria-label="`${row.user.name} verwijderen`" @click="remove(row)" />
          </div>
        </template>
      </UiDataTable>
      <UiLoadMore :has-more="list.hasMore()" :loading="list.loading.value" @more="list.loadMore()" />
    </UiCard>

    <InviteModal v-model:open="inviting" :org />
  </div>
</template>
