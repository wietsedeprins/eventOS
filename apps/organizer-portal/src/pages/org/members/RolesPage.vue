<script setup lang="ts">
import { computed, onMounted, ref } from 'vue'
import { errorMessage, type Role } from '@eventos/web-core'
import { UiAlert, UiCard, UiIcon, UiPageHeader, UiSpinner } from '@eventos/web-ui'
import { api } from '../../../api'
import TeamTabs from './TeamTabs.vue'

const props = defineProps<{ org: string }>()
const roles = ref<Role[] | null>(null)
const error = ref<string | null>(null)

const permissionLabels: Record<string, string> = {
  'organization.view': 'Organisatie bekijken',
  'organization.update': 'Organisatie en branding beheren',
  'members.view': 'Leden bekijken',
  'members.invite': 'Leden uitnodigen',
  'members.update': 'Rollen en status van leden wijzigen',
  'members.remove': 'Leden verwijderen',
  'roles.view': 'Rollen bekijken',
  'events.view_all': 'Alle evenementen bekijken',
  'events.create': 'Evenementen aanmaken',
  'events.manage_all': 'Alle evenementen beheren',
  'subscription.view': 'Abonnement bekijken',
  'audit.view': 'Activiteit (auditlog) bekijken',
  'event.view': 'Evenement bekijken',
  'event.update': 'Evenement wijzigen',
  'event.change_status': 'Status van evenement wijzigen',
  'event.delete': 'Evenement verwijderen',
  'event.members.view': 'Team bekijken',
  'event.members.manage': 'Team beheren',
}

onMounted(async () => {
  try {
    roles.value = (await api.get<{ data: Role[] }>(`/organizations/${props.org}/roles`)).data
  } catch (e) {
    error.value = errorMessage(e)
  }
})

const groups = computed(() => {
  const all = roles.value ?? []
  return (['organization', 'event'] as const).map((scope) => {
    const scoped = all.filter((r) => r.scope === scope)
    const permissions = [...new Set(scoped.flatMap((r) => r.permissions))].sort()
    return { scope, roles: scoped, permissions }
  })
})
</script>

<template>
  <div>
    <UiPageHeader title="Medewerkers" description="Beheer wie toegang heeft tot je organisatie en met welke rol." />
    <TeamTabs :org />
    <UiAlert v-if="error" tone="danger">{{ error }}</UiAlert>
    <div v-else-if="!roles" class="flex justify-center py-16 text-slate-400"><UiSpinner /></div>
    <div v-else class="space-y-6">
      <UiCard
        v-for="group in groups"
        :key="group.scope"
        :title="group.scope === 'organization' ? 'Rollen in de organisatie' : 'Rollen per evenement'"
        :description="group.scope === 'organization' ? 'Toegekend bij het uitnodigen of op de ledenpagina.' : 'Toegekend in het team van een evenement.'"
        :padded="false"
      >
        <div class="overflow-x-auto">
          <table class="min-w-full text-sm">
            <thead class="bg-slate-50/80">
              <tr>
                <th scope="col" class="px-4 py-2.5 text-left text-xs font-semibold tracking-wide text-slate-500 uppercase">Recht</th>
                <th v-for="role in group.roles" :key="role.key" scope="col" class="px-4 py-2.5 text-center text-xs font-semibold tracking-wide text-slate-500 uppercase">
                  {{ role.name }}
                </th>
              </tr>
            </thead>
            <tbody class="divide-y divide-slate-100">
              <tr v-for="permission in group.permissions" :key="permission">
                <td class="px-4 py-2.5 text-slate-700">{{ permissionLabels[permission] ?? permission }}</td>
                <td v-for="role in group.roles" :key="role.key" class="px-4 py-2.5 text-center">
                  <UiIcon v-if="role.permissions.includes(permission)" name="check" class="inline text-emerald-600" :size="18" />
                  <span v-else class="text-slate-300" aria-label="nee">–</span>
                </td>
              </tr>
            </tbody>
          </table>
        </div>
      </UiCard>
    </div>
  </div>
</template>
