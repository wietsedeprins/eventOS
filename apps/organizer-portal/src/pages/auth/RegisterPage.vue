<script setup lang="ts">
import { reactive } from 'vue'
import { useRouter } from 'vue-router'
import { UiAlert, UiAuthLayout, UiButton, UiInput, useAsync } from '@eventos/web-ui'
import { session } from '../../api'
import BrandMark from '../../components/BrandMark.vue'
import { platform } from '../../platform'

const router = useRouter()
const form = reactive({ name: '', email: '', password: '', password_confirmation: '' })

const register = useAsync(async () => {
  await session.register(form)
  await router.replace({ name: 'organizations' })
})
</script>

<template>
  <UiAuthLayout title="Account aanmaken" subtitle="Daarna maak je je organisatie aan.">
    <template #brand><BrandMark subtitle="Organizer Portal" /></template>
    <UiAlert v-if="!platform.allow_registration" tone="info">
      Registreren is momenteel enkel mogelijk via een uitnodiging van je organisatie.
    </UiAlert>
    <form v-else class="space-y-4" novalidate @submit.prevent="register.run()">
      <UiAlert v-if="register.message.value" tone="danger">{{ register.message.value }}</UiAlert>
      <UiInput v-model="form.name" label="Naam" autocomplete="name" required :error="register.field('name')" />
      <UiInput v-model="form.email" label="E-mailadres" type="email" autocomplete="email" required :error="register.field('email')" />
      <UiInput v-model="form.password" label="Wachtwoord" type="password" autocomplete="new-password" hint="Minstens 12 tekens." required :error="register.field('password')" />
      <UiInput v-model="form.password_confirmation" label="Herhaal wachtwoord" type="password" autocomplete="new-password" required />
      <UiButton type="submit" block :loading="register.loading.value">Account aanmaken</UiButton>
    </form>
    <template #footer>
      Al een account? <RouterLink :to="{ name: 'login' }" class="font-medium text-brand hover:underline">Aanmelden</RouterLink>
    </template>
  </UiAuthLayout>
</template>
