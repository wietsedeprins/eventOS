<script setup lang="ts">
import { computed } from 'vue'
import { ModuleKey, Permission } from '@eventos/web-core'
import { UiAlert, UiAppShell, type NavItem } from '@eventos/web-ui'
import OrganizationSwitcher from '../components/OrganizationSwitcher.vue'
import UserMenu from '../components/UserMenu.vue'
import { can, currentOrganization, hasModule } from '../organizations'
import { platform } from '../platform'

const props = defineProps<{ org: string }>()

const navigation = computed(() => {
  const p = { org: props.org }
  const main: NavItem[] = [
    { label: 'Dashboard', to: { name: 'dashboard', params: p }, icon: 'home', exact: true },
    { label: 'Evenementen', to: { name: 'events', params: p }, icon: 'calendar' },
  ]
  const organization: NavItem[] = []
  if (can(Permission.MembersView)) organization.push({ label: 'Medewerkers', to: { name: 'members', params: p }, icon: 'users' })
  organization.push({ label: 'Branding', to: { name: 'branding', params: p }, icon: 'palette' })
  if (hasModule(ModuleKey.WhiteLabel)) organization.push({ label: 'Domeinnamen', to: { name: 'domains', params: p }, icon: 'globe' })
  if (hasModule(ModuleKey.BrandedApp)) organization.push({ label: 'Eigen app', to: { name: 'apps', params: p }, icon: 'smartphone' })
  if (can(Permission.SubscriptionView)) organization.push({ label: 'Abonnement', to: { name: 'subscription', params: p }, icon: 'card' })
  organization.push({ label: 'Instellingen', to: { name: 'settings', params: p }, icon: 'cog' })
  if (can(Permission.AuditView)) organization.push({ label: 'Activiteit', to: { name: 'activity', params: p }, icon: 'activity' })
  return [{ items: main }, { title: 'Organisatie', items: organization }]
})
</script>

<template>
  <UiAppShell :navigation>
    <template #brand><OrganizationSwitcher /></template>
    <template #sidebar-footer><UserMenu /></template>
    <template #topbar-left>
      <p class="truncate text-sm text-slate-500">{{ $route.meta.title }}</p>
    </template>
    <template #banner>
      <div v-if="platform.announcement || currentOrganization?.status === 'suspended' || currentOrganization?.status === 'pending'" class="mx-auto max-w-7xl space-y-2 px-4 pt-4 sm:px-6 lg:px-8">
        <UiAlert v-if="platform.announcement" tone="info">{{ platform.announcement }}</UiAlert>
        <UiAlert v-if="currentOrganization?.status === 'suspended'" tone="danger" title="Organisatie opgeschort">
          Je kan gegevens raadplegen maar niets wijzigen. Neem contact op met het platform.
        </UiAlert>
        <UiAlert v-if="currentOrganization?.status === 'pending'" tone="warning" title="Nog niet geactiveerd">
          Je organisatie wacht op activatie door het platform. Je kan alvast evenementen voorbereiden.
        </UiAlert>
      </div>
    </template>
    <RouterView v-slot="{ Component }">
      <component :is="Component" :key="$route.params.org" />
    </RouterView>
  </UiAppShell>
</template>
