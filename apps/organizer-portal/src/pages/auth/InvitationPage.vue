<script setup lang="ts">
import { computed, onMounted, reactive, ref } from 'vue'
import { useRoute, useRouter } from 'vue-router'
import { errorMessage, roleLabel, type InvitationPreview, type Item, type MyOrganization, type User } from '@eventos/web-core'
import { UiAlert, UiAuthLayout, UiButton, UiInput, UiSpinner, useAsync } from '@eventos/web-ui'
import { api, session } from '../../api'
import BrandMark from '../../components/BrandMark.vue'
import { loadOrganizations } from '../../organizations'

/** Accept an invitation: with an existing account (sign in first) or by creating one. */
const route = useRoute()
const router = useRouter()
const token = String(route.query.token ?? '')
const preview = ref<InvitationPreview | null>(null)
const loadError = ref<string | null>(null)
const form = reactive({ name: '', password: '', password_confirmation: '' })

const signedInAs = computed(() => session.user.value)
const emailMatches = computed(() => signedInAs.value?.email.toLowerCase() === preview.value?.email.toLowerCase())

onMounted(async () => {
  try {
    preview.value = (await api.post<Item<InvitationPreview>>('/invitations/preview', { token })).data
  } catch (e) {
    loadError.value = errorMessage(e)
  }
})

async function openOrganization(organizationId: string): Promise<void> {
  await loadOrganizations(true)
  await router.replace({ name: 'dashboard', params: { org: organizationId } })
}

const accept = useAsync(async () => {
  const response = await api.post<{ data: MyOrganization }>('/invitations/accept', { token })
  await openOrganization(response.data.organization.id)
})

const register = useAsync(async () => {
  const response = await api.post<{ data: { user: User; organization: { id: string } } }>('/invitations/register', { token, ...form })
  session.setUser(response.data.user)
  await openOrganization(response.data.organization.id)
})
</script>

<template>
  <UiAuthLayout title="Uitnodiging" :subtitle="preview ? `Je bent uitgenodigd voor ${preview.organization.name}.` : undefined">
    <template #brand><BrandMark subtitle="Organizer Portal" /></template>

    <UiAlert v-if="!token" tone="danger">Deze uitnodigingslink is onvolledig.</UiAlert>
    <UiAlert v-else-if="loadError" tone="danger">{{ loadError }}</UiAlert>
    <div v-else-if="!preview" class="flex justify-center py-6 text-slate-400"><UiSpinner /></div>

    <div v-else class="space-y-5">
      <dl class="rounded-xl bg-slate-50 p-4 text-sm">
        <div class="flex justify-between gap-4"><dt class="text-slate-500">Organisatie</dt><dd class="font-medium">{{ preview.organization.name }}</dd></div>
        <div class="mt-2 flex justify-between gap-4"><dt class="text-slate-500">Rol</dt><dd class="font-medium">{{ roleLabel(preview.role) }}</dd></div>
        <div class="mt-2 flex justify-between gap-4"><dt class="text-slate-500">E-mailadres</dt><dd class="truncate font-medium">{{ preview.email }}</dd></div>
      </dl>

      <!-- Signed in -->
      <template v-if="signedInAs">
        <UiAlert v-if="!emailMatches" tone="warning">
          Je bent aangemeld als {{ signedInAs.email }}. Meld je aan met {{ preview.email }} om deze uitnodiging te aanvaarden.
        </UiAlert>
        <template v-else>
          <UiAlert v-if="accept.message.value" tone="danger">{{ accept.message.value }}</UiAlert>
          <UiButton block :loading="accept.loading.value" @click="accept.run()">Uitnodiging aanvaarden</UiButton>
        </template>
      </template>

      <!-- Existing account, not signed in -->
      <template v-else-if="preview.account_exists">
        <p class="text-sm text-slate-600">Er bestaat al een account voor dit e-mailadres. Meld je aan om de uitnodiging te aanvaarden.</p>
        <UiButton block :to="{ name: 'login', query: { redirect: route.fullPath } }">Aanmelden</UiButton>
      </template>

      <!-- New account -->
      <form v-else class="space-y-4" novalidate @submit.prevent="register.run()">
        <UiAlert v-if="register.message.value" tone="danger">{{ register.message.value }}</UiAlert>
        <UiInput v-model="form.name" label="Naam" autocomplete="name" required :error="register.field('name')" />
        <UiInput v-model="form.password" label="Kies een wachtwoord" type="password" autocomplete="new-password" hint="Minstens 12 tekens." required :error="register.field('password')" />
        <UiInput v-model="form.password_confirmation" label="Herhaal wachtwoord" type="password" autocomplete="new-password" required />
        <UiButton type="submit" block :loading="register.loading.value">Account aanmaken en aanvaarden</UiButton>
      </form>
    </div>
  </UiAuthLayout>
</template>
