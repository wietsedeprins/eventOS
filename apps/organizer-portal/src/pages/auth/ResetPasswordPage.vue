<script setup lang="ts">
import { reactive, ref } from 'vue'
import { useRoute } from 'vue-router'
import { UiAlert, UiAuthLayout, UiButton, UiInput, useAsync } from '@eventos/web-ui'
import { api } from '../../api'
import BrandMark from '../../components/BrandMark.vue'

const route = useRoute()
const form = reactive({
  token: String(route.query.token ?? ''),
  email: String(route.query.email ?? ''),
  password: '',
  password_confirmation: '',
})
const done = ref<string | null>(null)
const submit = useAsync(async () => {
  done.value = (await api.post<{ message: string }>('/auth/reset-password', form)).message
})
</script>

<template>
  <UiAuthLayout title="Nieuw wachtwoord kiezen">
    <template #brand><BrandMark subtitle="Organizer Portal" /></template>
    <div v-if="done" class="space-y-4">
      <UiAlert tone="success">{{ done }}</UiAlert>
      <UiButton :to="{ name: 'login' }" block>Naar aanmelden</UiButton>
    </div>
    <form v-else class="space-y-4" novalidate @submit.prevent="submit.run()">
      <UiAlert v-if="!form.token" tone="warning">Deze link is onvolledig. Vraag een nieuwe herstellink aan.</UiAlert>
      <UiAlert v-if="submit.message.value" tone="danger">{{ submit.message.value }}</UiAlert>
      <UiInput v-model="form.email" label="E-mailadres" type="email" autocomplete="email" required :error="submit.field('email')" />
      <UiInput v-model="form.password" label="Nieuw wachtwoord" type="password" autocomplete="new-password" hint="Minstens 12 tekens." required :error="submit.field('password')" />
      <UiInput v-model="form.password_confirmation" label="Herhaal wachtwoord" type="password" autocomplete="new-password" required />
      <UiButton type="submit" block :loading="submit.loading.value" :disabled="!form.token">Wachtwoord opslaan</UiButton>
    </form>
  </UiAuthLayout>
</template>
