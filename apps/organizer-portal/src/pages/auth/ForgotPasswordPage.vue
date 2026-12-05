<script setup lang="ts">
import { ref } from 'vue'
import { UiAlert, UiAuthLayout, UiButton, UiInput, useAsync } from '@eventos/web-ui'
import { api } from '../../api'
import BrandMark from '../../components/BrandMark.vue'

const email = ref('')
const sent = ref<string | null>(null)
const submit = useAsync(async () => {
  sent.value = (await api.post<{ message: string }>('/auth/forgot-password', { email: email.value })).message
})
</script>

<template>
  <UiAuthLayout title="Wachtwoord vergeten" subtitle="We sturen je een link om een nieuw wachtwoord te kiezen.">
    <template #brand><BrandMark subtitle="Organizer Portal" /></template>
    <UiAlert v-if="sent" tone="success">{{ sent }}</UiAlert>
    <form v-else class="space-y-4" novalidate @submit.prevent="submit.run()">
      <UiAlert v-if="submit.message.value" tone="danger">{{ submit.message.value }}</UiAlert>
      <UiInput v-model="email" label="E-mailadres" type="email" autocomplete="email" required :error="submit.field('email')" />
      <UiButton type="submit" block :loading="submit.loading.value">Herstellink versturen</UiButton>
    </form>
    <template #footer>
      <RouterLink :to="{ name: 'login' }" class="font-medium text-brand hover:underline">Terug naar aanmelden</RouterLink>
    </template>
  </UiAuthLayout>
</template>
