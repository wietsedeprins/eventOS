<script setup lang="ts">
import { UiAppShell, UiBadge, type NavItem } from '@eventos/web-ui'
import BrandMark from '../components/BrandMark.vue'
import UserMenu from '../components/UserMenu.vue'

const navigation: { title?: string; items: NavItem[] }[] = [
  { items: [{ label: 'Dashboard', to: { name: 'dashboard' }, icon: 'chart', exact: true }] },
  {
    title: 'Klanten',
    items: [
      { label: 'Organisaties', to: { name: 'organizations' }, icon: 'building' },
      { label: 'Gebruikers', to: { name: 'users' }, icon: 'users' },
      { label: 'Evenementen', to: { name: 'events' }, icon: 'calendar' },
    ],
  },
  {
    title: 'Facturatie',
    items: [
      { label: 'Abonnementen', to: { name: 'subscriptions' }, icon: 'card' },
      { label: 'Plannen', to: { name: 'plans' }, icon: 'ticket' },
    ],
  },
  {
    title: 'Platform',
    items: [
      { label: 'Auditlog', to: { name: 'audit-logs' }, icon: 'shield' },
      { label: 'Instellingen', to: { name: 'settings' }, icon: 'cog' },
    ],
  },
]
</script>

<template>
  <UiAppShell :navigation>
    <template #brand><BrandMark /></template>
    <template #sidebar-footer><UserMenu /></template>
    <template #topbar-left>
      <p class="truncate text-sm text-slate-500">{{ $route.meta.title }}</p>
    </template>
    <template #topbar>
      <UiBadge tone="warning">Platformbeheer · cross-tenant</UiBadge>
    </template>
    <RouterView />
  </UiAppShell>
</template>
