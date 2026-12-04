<script setup lang="ts">
import { computed, inject, onMounted, ref } from 'vue'
import { errorMessage, Permission, roleLabel, type EventMember, type Member, type Paginated, type Role } from '@eventos/web-core'
import { UiAlert, UiAvatar, UiButton, UiCard, UiDataTable, UiEmptyState, UiModal, UiSelect, useAsync, useConfirm, useToast, type TableColumn } from '@eventos/web-ui'
import { api } from '../../../api'
import { can } from '../../../organizations'
import { eventContextKey } from './eventContext'

const props = defineProps<{ org: string; event: string }>()
const context = inject(eventContextKey)!
const toast = useToast()
const { confirm } = useConfirm()

const members = ref<EventMember[]>([])
const orgMembers = ref<Member[]>([])
const eventRoles = ref<{ value: string; label: string }[]>([
  { value: 'event.event_manager', label: roleLabel('event.event_manager') },
  { value: 'event.staff', label: roleLabel('event.staff') },
])
const loading = ref(true)
const error = ref<string | null>(null)
const adding = ref(false)
const form = ref({ user: '', role: 'event.staff' })
const canManage = computed(() => context.event.value?.abilities?.manage_members ?? false)
const base = computed(() => `/organizations/${props.org}/events/${props.event}/members`)

async function load(): Promise<void> {
  loading.value = true
  try {
    members.value = (await api.get<Paginated<EventMember>>(base.value, { limit: 200 })).data
    error.value = null
  } catch (e) {
    error.value = errorMessage(e)
  } finally {
    loading.value = false
  }
}

onMounted(async () => {
  await load()
  if (can(Permission.RolesView)) {
    const roles = (await api.get<{ data: Role[] }>(`/organizations/${props.org}/roles`).catch(() => ({ data: [] as Role[] }))).data
    const scoped = roles.filter((r) => r.scope === 'event')
    if (scoped.length) eventRoles.value = scoped.map((r) => ({ value: r.key, label: r.name }))
  }
})

async function openAdd(): Promise<void> {
  adding.value = true
  form.value = { user: '', role: 'event.staff' }
  if (orgMembers.value.length === 0 && can(Permission.MembersView)) {
    orgMembers.value = (await api.get<Paginated<Member>>(`/organizations/${props.org}/members`, { limit: 200 }).catch(() => ({ data: [] as Member[] }) as Paginated<Member>)).data
  }
}

const candidates = computed(() =>
  orgMembers.value
    .filter((m) => m.status === 'active' && !members.value.some((em) => em.user.id === m.user.id))
    .map((m) => ({ value: m.user.id, label: `${m.user.name} (${m.user.email})` })),
)

const add = useAsync(async () => {
  await api.post(base.value, form.value)
  adding.value = false
  toast.success('Teamlid toegevoegd.')
  await load()
})

async function changeRole(member: EventMember, role: string): Promise<void> {
  try {
    await api.patch(`${base.value}/${member.id}`, { role })
    toast.success('Rol gewijzigd.')
    await load()
  } catch (e) {
    toast.error(errorMessage(e))
  }
}

async function remove(member: EventMember): Promise<void> {
  const { confirmed } = await confirm({ title: 'Uit het team verwijderen?', message: `${member.user.name} verliest de toegang tot dit evenement.`, confirmLabel: 'Verwijderen', tone: 'danger' })
  if (!confirmed) return
  try {
    await api.delete(`${base.value}/${member.id}`)
    toast.success('Teamlid verwijderd.')
    await load()
  } catch (e) {
    toast.error(errorMessage(e))
  }
}

const columns: TableColumn[] = [
  { key: 'user', label: 'Naam' },
  { key: 'role', label: 'Rol' },
  { key: 'actions', label: '', align: 'right' },
]
</script>

<template>
  <UiCard title="Team van dit evenement" description="Medewerkers zien enkel de evenementen waaraan ze zijn toegewezen." :padded="false">
    <template v-if="canManage" #actions>
      <UiButton size="sm" icon="plus" @click="openAdd">Teamlid toevoegen</UiButton>
    </template>
    <UiAlert v-if="error" tone="danger" class="m-4">{{ error }}</UiAlert>
    <UiDataTable :columns :rows="members" row-key="id" :loading caption="Team">
      <template #cell-user="{ row }">
        <div class="flex items-center gap-3">
          <UiAvatar :name="row.user.name" size="sm" />
          <div class="min-w-0">
            <p class="font-medium text-slate-900">{{ row.user.name }}</p>
            <p class="truncate text-xs text-slate-500">{{ row.user.email }}</p>
          </div>
        </div>
      </template>
      <template #cell-role="{ row }">
        <select
          v-if="canManage"
          :value="row.role"
          class="rounded-lg border border-slate-300 bg-white py-1.5 pr-8 pl-2 text-sm"
          :aria-label="`Rol van ${row.user.name}`"
          @change="changeRole(row, ($event.target as HTMLSelectElement).value)"
        >
          <option v-for="role in eventRoles" :key="role.value" :value="role.value">{{ role.label }}</option>
        </select>
        <span v-else>{{ roleLabel(row.role) }}</span>
      </template>
      <template #cell-actions="{ row }">
        <UiButton v-if="canManage" variant="ghost" size="sm" icon="trash" :aria-label="`${row.user.name} verwijderen`" @click="remove(row)" />
      </template>
      <template #empty>
        <UiEmptyState icon="users" title="Nog geen team" description="Wijs medewerkers toe aan dit evenement." />
      </template>
    </UiDataTable>

    <UiModal v-model:open="adding" title="Teamlid toevoegen" description="Enkel actieve leden van je organisatie kunnen toegevoegd worden.">
      <form id="add-member" class="space-y-4" novalidate @submit.prevent="add.run()">
        <UiAlert v-if="add.message.value" tone="danger">{{ add.message.value }}</UiAlert>
        <UiAlert v-if="!can(Permission.MembersView)" tone="info">Je kan de ledenlijst niet bekijken. Vraag een organisatiebeheerder om mensen toe te voegen.</UiAlert>
        <UiSelect v-model="form.user" label="Medewerker" :options="candidates" placeholder="Kies een medewerker" required :error="add.field('user')" />
        <UiSelect v-model="form.role" label="Rol in dit evenement" :options="eventRoles" required :error="add.field('role')" />
      </form>
      <template #footer>
        <UiButton variant="secondary" @click="adding = false">Annuleren</UiButton>
        <UiButton type="submit" form="add-member" :loading="add.loading.value" :disabled="!form.user">Toevoegen</UiButton>
      </template>
    </UiModal>
  </UiCard>
</template>
