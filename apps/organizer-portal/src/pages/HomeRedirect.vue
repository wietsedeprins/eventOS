<script setup lang="ts">
/** "/" → the only organization, or the organization picker. */
import { onMounted } from 'vue'
import { useRouter } from 'vue-router'
import { UiSpinner } from '@eventos/web-ui'
import { loadOrganizations } from '../organizations'

const router = useRouter()

onMounted(async () => {
  const mine = await loadOrganizations(true).catch(() => [])
  const usable = mine.filter((m) => m.membership.status === 'active' && m.organization.status !== 'closed')
  if (usable.length === 1) {
    await router.replace({ name: 'dashboard', params: { org: usable[0]!.organization.id } })
  } else {
    await router.replace({ name: 'organizations' })
  }
})
</script>

<template>
  <div class="flex min-h-dvh items-center justify-center text-slate-400"><UiSpinner :size="28" /></div>
</template>
