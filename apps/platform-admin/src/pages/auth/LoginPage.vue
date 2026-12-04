<script setup lang="ts">
import { ref } from 'vue'
import { useRoute, useRouter } from 'vue-router'
import { UiAlert, UiAuthLayout, UiButton, UiInput, useAsync } from '@eventos/web-ui'
import { session } from '../../api'
import { isPlatformAdmin } from '../../access'
import BrandMark from '../../components/BrandMark.vue'

const route = useRoute()
const router = useRouter()
const email = ref('')
const password = ref('')
const denied = ref(false)

const login = useAsync(async () => {
  denied.value = false
  const user = await session.login(email.value, password.value)
  if (!isPlatformAdmin(user)) {
    // Do not keep a session on the admin console for accounts that cannot use it.
    await session.logout().catch(() => undefined)
    denied.value = true
    return
  }
  const redirect = typeof route.query.redirect === 'string' && route.query.redirect.startsWith('/') ? route.query.redirect : '/'
  await router.replace(redirect)
})
</script>

<template>
  <UiAuthLayout title="Platformbeheer" subtitle="Alleen voor EventOS-beheerders.">
    <template #brand><BrandMark /></template>
    <form class="space-y-4" novalidate @submit.prevent="login.run()">
      <UiAlert v-if="denied" tone="danger" title="Geen toegang">Dit account is geen platformbeheerder. Organisatoren melden zich aan in het Organizer Portal.</UiAlert>
      <UiAlert v-else-if="login.message.value" tone="danger">{{ login.message.value }}</UiAlert>
      <UiInput v-model="email" label="E-mailadres" type="email" autocomplete="username" required autofocus :error="login.field('email')" />
      <UiInput v-model="password" label="Wachtwoord" type="password" autocomplete="current-password" required :error="login.field('password')" />
      <UiButton type="submit" block :loading="login.loading.value">Aanmelden</UiButton>
    </form>
    <template #footer>Elke actie in deze console wordt gelogd in de auditlog.</template>
  </UiAuthLayout>
</template>
