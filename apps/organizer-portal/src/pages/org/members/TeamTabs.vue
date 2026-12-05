<script setup lang="ts">
import { computed } from 'vue'
import { Permission } from '@eventos/web-core'
import { UiTabs } from '@eventos/web-ui'
import { can } from '../../../organizations'

const props = defineProps<{ org: string }>()
const tabs = computed(() => {
  const p = { org: props.org }
  const list = [{ label: 'Leden', to: { name: 'members', params: p }, exact: true }]
  if (can(Permission.MembersInvite)) list.push({ label: 'Uitnodigingen', to: { name: 'invitations', params: p }, exact: true })
  if (can(Permission.RolesView)) list.push({ label: 'Rollen en rechten', to: { name: 'roles', params: p }, exact: true })
  return list
})
</script>

<template>
  <div class="mb-6"><UiTabs :tabs /></div>
</template>
