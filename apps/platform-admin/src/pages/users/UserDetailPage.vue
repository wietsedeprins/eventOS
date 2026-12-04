<script setup lang="ts">
import { computed, onMounted, ref, watch } from 'vue'
import {
  errorMessage, formatDateTime, formatDate, membershipStatusLabels, roleLabel,
  type AdminUserDetail, type Item, type User,
} from '@eventos/web-core'
import { UiAlert, UiAvatar, UiBadge, UiButton, UiCard, UiDataTable, UiDescriptionList, UiEmptyState, UiPageHeader, UiSpinner, UiStatusBadge, useConfirm, useToast, type TableColumn } from '@eventos/web-ui'
import { api, session } from '../../api'
import StatusBadge from '../../components/StatusBadge.vue'

const props = defineProps<{ id: string }>()
const { confirm } = useConfirm()
const toast = useToast()
const user = ref<AdminUserDetail | null>(null)
const error = ref<string | null>(null)

async function load(): Promise<void> {
  error.value = null
  try {
    user.value = (await api.get<Item<AdminUserDetail>>(`/admin/users/${props.id}`)).data
  } catch (e) {
    error.value = errorMessage(e)
  }
}
onMounted(load)
watch(() => props.id, load)

const isSelf = computed(() => user.value?.id === session.user.value?.id)

async function setStatus(status: 'active' | 'disabled'): Promise<void> {
  if (!user.value) return
  const disabling = status === 'disabled'
  const result = await confirm({
    title: disabling ? `${user.value.name} deactiveren` : `${user.value.name} heractiveren`,
    message: disabling
      ? 'De gebruiker wordt overal afgemeld (alle sessies en tokens worden ingetrokken) en kan zich niet meer aanmelden.'
      : 'De gebruiker kan zich opnieuw aanmelden.',
    confirmLabel: disabling ? 'Deactiveren' : 'Heractiveren',
    tone: disabling ? 'danger' : 'primary',
    reason: { label: 'Reden (wordt gelogd)', required: true },
  })
  if (!result.confirmed) return
  try {
    await api.post<Item<User>>(`/admin/users/${user.value.id}/status`, { status, reason: result.reason })
    toast.success(disabling ? 'Gebruiker gedeactiveerd.' : 'Gebruiker heractiveerd.')
    await load()
  } catch (e) {
    toast.error(errorMessage(e))
  }
}

const details = computed(() => {
  const u = user.value
  if (!u) return []
  return [
    { label: 'E-mailadres', value: u.email },
    { label: 'E-mail bevestigd', value: u.email_verified ? 'Ja' : 'Nee' },
    { label: 'Taal', value: u.locale },
    { label: 'Geregistreerd', value: formatDateTime(u.created_at) },
    { label: 'Laatst aangemeld', value: u.last_login_at ? formatDateTime(u.last_login_at) : 'Nooit' },
    { label: 'Actieve API-tokens', value: u.active_tokens },
  ]
})

const columns: TableColumn[] = [
  { key: 'organization', label: 'Organisatie' },
  { key: 'role', label: 'Rol' },
  { key: 'joined', label: 'Lid sinds', hideOnMobile: true },
  { key: 'status', label: 'Status', align: 'right' },
]
</script>

<template>
  <div>
    <UiAlert v-if="error" tone="danger">{{ error }}</UiAlert>
    <div v-else-if="!user" class="flex justify-center py-20 text-slate-400"><UiSpinner :size="28" /></div>

    <template v-else>
      <UiPageHeader :title="user.name" :description="user.email" :back="{ label: 'Gebruikers', to: { name: 'users' } }">
        <template #badge>
          <StatusBadge kind="user" :status="user.status" />
          <UiBadge v-if="user.is_platform_admin" tone="info">Platformbeheerder</UiBadge>
        </template>
        <template #actions>
          <template v-if="!isSelf">
            <UiButton v-if="user.status === 'active'" variant="danger" @click="setStatus('disabled')">Deactiveren</UiButton>
            <UiButton v-else @click="setStatus('active')">Heractiveren</UiButton>
          </template>
        </template>
      </UiPageHeader>

      <UiAlert v-if="isSelf" tone="info" class="mb-6">Dit is je eigen account. Je kan jezelf niet deactiveren.</UiAlert>

      <div class="grid gap-6 lg:grid-cols-3">
        <UiCard class="min-w-0" title="Account">
          <div class="mb-4 flex items-center gap-3">
            <UiAvatar :name="user.name" size="lg" />
            <div>
              <p class="font-medium text-slate-900">{{ user.name }}</p>
              <p class="text-sm text-slate-500">{{ user.email }}</p>
            </div>
          </div>
          <UiDescriptionList :items="details" />
          <p v-if="user.is_platform_admin" class="mt-4 text-xs text-slate-500">
            Platformbeheerders worden alleen via de console toegekend of ingetrokken (<code>eventos:platform-admin</code>).
          </p>
        </UiCard>

        <UiCard class="min-w-0 lg:col-span-2" title="Lidmaatschappen" :description="`${user.memberships.length} organisatie(s)`" :padded="false">
          <UiDataTable :columns :rows="user.memberships" row-key="id" caption="Lidmaatschappen">
            <template #cell-organization="{ row }">
              <RouterLink :to="{ name: 'organization', params: { id: row.organization.id } }" class="font-medium text-slate-900 hover:underline">{{ row.organization.name }}</RouterLink>
              <StatusBadge v-if="row.organization.status !== 'active'" class="ml-2" kind="organization" :status="row.organization.status" />
            </template>
            <template #cell-role="{ row }">{{ roleLabel(row.role) }}</template>
            <template #cell-joined="{ row }">{{ row.joined_at ? formatDate(row.joined_at) : '—' }}</template>
            <template #cell-status="{ row }"><UiStatusBadge :status="row.status" :labels="membershipStatusLabels" /></template>
            <template #empty><UiEmptyState icon="building" title="Geen lidmaatschappen" description="Deze gebruiker is nog geen lid van een organisatie." /></template>
          </UiDataTable>
        </UiCard>
      </div>
    </template>
  </div>
</template>
