<script setup lang="ts">
import { ref } from 'vue'
import { useRouter } from 'vue-router'
import { UiAvatar, UiIcon } from '@eventos/web-ui'
import { session } from '../api'
import { resetOrganizations } from '../organizations'

const router = useRouter()
const open = ref(false)

async function logout(): Promise<void> {
  await session.logout().catch(() => undefined)
  resetOrganizations()
  await router.push({ name: 'login' })
}
</script>

<template>
  <div v-if="session.user.value" class="relative">
    <button
      type="button"
      class="flex w-full items-center gap-3 rounded-lg p-2 text-left hover:bg-slate-100"
      :aria-expanded="open"
      aria-haspopup="menu"
      @click="open = !open"
    >
      <UiAvatar :name="session.user.value.name" size="sm" />
      <span class="min-w-0 flex-1">
        <span class="block truncate text-sm font-medium text-slate-800">{{ session.user.value.name }}</span>
        <span class="block truncate text-xs text-slate-500">{{ session.user.value.email }}</span>
      </span>
      <UiIcon name="chevron-down" :size="16" class="text-slate-400" />
    </button>
    <div v-if="open" class="fixed inset-0 z-10" @click="open = false" />
    <div v-if="open" role="menu" class="absolute bottom-full left-0 z-20 mb-2 w-full rounded-xl border border-slate-200 bg-white p-1 shadow-lg">
      <RouterLink role="menuitem" :to="{ name: 'profile' }" class="flex items-center gap-2 rounded-lg px-3 py-2 text-sm text-slate-700 hover:bg-slate-100" @click="open = false">
        <UiIcon name="user" :size="16" />Mijn profiel
      </RouterLink>
      <RouterLink role="menuitem" :to="{ name: 'organizations' }" class="flex items-center gap-2 rounded-lg px-3 py-2 text-sm text-slate-700 hover:bg-slate-100" @click="open = false">
        <UiIcon name="swap" :size="16" />Andere organisatie
      </RouterLink>
      <button role="menuitem" type="button" class="flex w-full items-center gap-2 rounded-lg px-3 py-2 text-sm text-red-600 hover:bg-red-50" @click="logout">
        <UiIcon name="logout" :size="16" />Afmelden
      </button>
    </div>
  </div>
</template>
