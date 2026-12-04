<script setup lang="ts">
import { useRouter } from 'vue-router'
import { UiAvatar, UiIcon } from '@eventos/web-ui'
import { session } from '../api'

const router = useRouter()

async function logout(): Promise<void> {
  await session.logout().catch(() => undefined)
  await router.push({ name: 'login' })
}
</script>

<template>
  <div v-if="session.user.value" class="flex items-center gap-3 rounded-lg p-2">
    <UiAvatar :name="session.user.value.name" size="sm" />
    <span class="min-w-0 flex-1">
      <span class="block truncate text-sm font-medium text-slate-800">{{ session.user.value.name }}</span>
      <span class="block truncate text-xs text-slate-500">{{ session.user.value.email }}</span>
    </span>
    <button type="button" class="rounded-lg p-1.5 text-slate-500 hover:bg-red-50 hover:text-red-600" aria-label="Afmelden" title="Afmelden" @click="logout">
      <UiIcon name="logout" :size="18" />
    </button>
  </div>
</template>
