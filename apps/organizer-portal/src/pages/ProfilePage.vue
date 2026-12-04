<script setup lang="ts">
import { reactive } from 'vue'
import { useRouter } from 'vue-router'
import type { Item, User } from '@eventos/web-core'
import { UiAlert, UiButton, UiCard, UiInput, UiPageHeader, UiSelect, useAsync, useConfirm, useToast } from '@eventos/web-ui'
import { api, session } from '../api'
import BrandMark from '../components/BrandMark.vue'
import { resetOrganizations } from '../organizations'
import { localeOptions } from '../options'

const router = useRouter()
const toast = useToast()
const { confirm } = useConfirm()
const profile = reactive({ name: session.user.value?.name ?? '', locale: session.user.value?.locale ?? 'nl' })
const passwords = reactive({ current_password: '', password: '', password_confirmation: '' })

const saveProfile = useAsync(async () => {
  session.setUser((await api.patch<Item<User>>('/me', profile)).data)
  toast.success('Profiel opgeslagen.')
})

const changePassword = useAsync(async () => {
  await api.put('/me/password', passwords)
  Object.assign(passwords, { current_password: '', password: '', password_confirmation: '' })
  toast.success('Wachtwoord gewijzigd. Andere sessies zijn afgemeld.')
})

async function logoutEverywhere(): Promise<void> {
  const { confirmed } = await confirm({
    title: 'Overal afmelden?',
    message: 'Al je sessies en toegangssleutels op andere toestellen worden beëindigd, ook deze.',
    confirmLabel: 'Overal afmelden',
    tone: 'danger',
  })
  if (!confirmed) return
  await api.post('/auth/logout-all').catch(() => undefined)
  session.clear()
  resetOrganizations()
  await router.push({ name: 'login' })
}
</script>

<template>
  <div class="min-h-dvh bg-slate-50">
    <header class="border-b border-slate-200 bg-white">
      <div class="mx-auto flex max-w-3xl items-center justify-between px-4 py-4">
        <BrandMark subtitle="Organizer Portal" />
        <UiButton variant="ghost" icon="chevron-left" :to="{ name: 'home' }">Terug</UiButton>
      </div>
    </header>
    <main class="mx-auto max-w-3xl space-y-6 px-4 py-10">
      <UiPageHeader title="Mijn profiel" :description="session.user.value?.email" />

      <UiCard title="Gegevens">
        <form id="profile" class="grid gap-4 sm:grid-cols-2" novalidate @submit.prevent="saveProfile.run()">
          <UiAlert v-if="saveProfile.message.value" tone="danger" class="sm:col-span-2">{{ saveProfile.message.value }}</UiAlert>
          <UiInput v-model="profile.name" label="Naam" required :error="saveProfile.field('name')" />
          <UiSelect v-model="profile.locale" label="Taal" :options="localeOptions" :error="saveProfile.field('locale')" />
        </form>
        <template #footer><UiButton type="submit" form="profile" :loading="saveProfile.loading.value">Opslaan</UiButton></template>
      </UiCard>

      <UiCard title="Wachtwoord wijzigen" description="Na het wijzigen worden je andere sessies afgemeld.">
        <form id="password" class="grid gap-4 sm:grid-cols-2" novalidate @submit.prevent="changePassword.run()">
          <UiAlert v-if="changePassword.message.value" tone="danger" class="sm:col-span-2">{{ changePassword.message.value }}</UiAlert>
          <div class="sm:col-span-2">
            <UiInput v-model="passwords.current_password" label="Huidig wachtwoord" type="password" autocomplete="current-password" required :error="changePassword.field('current_password')" />
          </div>
          <UiInput v-model="passwords.password" label="Nieuw wachtwoord" type="password" autocomplete="new-password" hint="Minstens 12 tekens." required :error="changePassword.field('password')" />
          <UiInput v-model="passwords.password_confirmation" label="Herhaal nieuw wachtwoord" type="password" autocomplete="new-password" required />
        </form>
        <template #footer><UiButton type="submit" form="password" :loading="changePassword.loading.value">Wachtwoord wijzigen</UiButton></template>
      </UiCard>

      <UiCard title="Sessies" description="Vermoed je dat iemand anders toegang heeft? Meld je dan overal af.">
        <UiButton variant="danger" icon="logout" @click="logoutEverywhere">Overal afmelden</UiButton>
      </UiCard>
    </main>
  </div>
</template>
