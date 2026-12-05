<script setup lang="ts">
import { useRouter } from 'vue-router'
import { UiButton } from '@eventos/web-ui'
import { session } from '../api'

const router = useRouter()

async function switchAccount(): Promise<void> {
  await session.logout().catch(() => undefined)
  await router.push({ name: 'login' })
}
</script>

<template>
  <div class="flex min-h-dvh flex-col items-center justify-center px-4 text-center">
    <p class="text-sm font-semibold text-red-600">Geen toegang</p>
    <h1 class="mt-2 text-2xl font-semibold tracking-tight">Dit is de platformconsole</h1>
    <p class="mt-2 max-w-md text-sm text-slate-500">
      Alleen EventOS-platformbeheerders kunnen deze console gebruiken. Ben je organisator? Meld je dan aan in het Organizer Portal.
    </p>
    <UiButton class="mt-6" variant="secondary" @click="switchAccount">Met een ander account aanmelden</UiButton>
  </div>
</template>
