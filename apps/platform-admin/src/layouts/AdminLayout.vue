<script setup lang="ts">
import { UiAppShell, UiBadge, type NavItem } from '@eventos/web-ui'
import BrandMark from '../components/BrandMark.vue'
import UserMenu from '../components/UserMenu.vue'

const navigation: { title?: string; items: NavItem[] }[] = [
  { items: [{ label: 'Dashboard', to: { name: 'dashboard' }, icon: 'chart', exact: true }] },
  {
    title: 'Klanten',
    items: [
      { label: 'Klantenoverzicht', to: { name: 'customers' }, icon: 'chart' },
      { label: 'Organisaties', to: { name: 'organizations' }, icon: 'building' },
      { label: 'Gebruikers', to: { name: 'users' }, icon: 'users' },
      { label: 'Evenementen', to: { name: 'events' }, icon: 'calendar' },
    ],
  },
  {
    title: 'Facturatie',
    items: [
      { label: 'Financiën', to: { name: 'finance' }, icon: 'activity' },
      { label: 'Facturatievoorbereiding', to: { name: 'invoices' }, icon: 'list' },
      { label: 'Abonnementen', to: { name: 'subscriptions' }, icon: 'card' },
      { label: 'Pakketten en modules', to: { name: 'plans' }, icon: 'ticket' },
    ],
  },
  {
    title: 'White-label',
    items: [
      { label: 'Branded apps', to: { name: 'branded-apps' }, icon: 'smartphone' },
      { label: 'Domeinnamen', to: { name: 'domains' }, icon: 'globe' },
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
