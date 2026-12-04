<script setup lang="ts">
import { ref } from 'vue'
import { useRoute, useRouter } from 'vue-router'
import { UiAlert, UiAuthLayout, UiButton, UiInput, useAsync } from '@eventos/web-ui'
import { session } from '../../api'
import BrandMark from '../../components/BrandMark.vue'
import { platform } from '../../platform'

const route = useRoute()
const router = useRouter()
const email = ref('')
const password = ref('')

const login = useAsync(async () => {
  await session.login(email.value, password.value)
  const redirect = typeof route.query.redirect === 'string' && route.query.redirect.startsWith('/') ? route.query.redirect : '/'
  await router.replace(redirect)
})
</script>

<template>
  <UiAuthLayout title="Aanmelden" subtitle="Beheer je organisatie en evenementen.">
    <template #brand><BrandMark subtitle="Organizer Portal" /></template>
    <form class="space-y-4" novalidate @submit.prevent="login.run()">
      <UiAlert v-if="login.message.value" tone="danger">{{ login.message.value }}</UiAlert>
      <UiInput v-model="email" label="E-mailadres" type="email" autocomplete="username" required autofocus :error="login.field('email')" />
      <UiInput v-model="password" label="Wachtwoord" type="password" autocomplete="current-password" required :error="login.field('password')" />
      <div class="flex justify-end">
        <RouterLink :to="{ name: 'forgot-password' }" class="text-sm font-medium text-brand hover:underline">Wachtwoord vergeten?</RouterLink>
      </div>
      <UiButton type="submit" block :loading="login.loading.value">Aanmelden</UiButton>
    </form>
    <template v-if="platform.allow_registration" #footer>
      Nog geen account?
      <RouterLink :to="{ name: 'register' }" class="font-medium text-brand hover:underline">Account aanmaken</RouterLink>
    </template>
  </UiAuthLayout>
</template>
