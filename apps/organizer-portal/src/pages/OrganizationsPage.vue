<script setup lang="ts">
import { onMounted, reactive, ref } from 'vue'
import { useRouter } from 'vue-router'
import { membershipStatusLabels, organizationStatusLabels, roleLabel, type Item, type Organization } from '@eventos/web-core'
import { UiAlert, UiAvatar, UiBadge, UiButton, UiCard, UiEmptyState, UiIcon, UiInput, UiModal, UiSelect, UiSpinner, useAsync } from '@eventos/web-ui'
import { api } from '../api'
import BrandMark from '../components/BrandMark.vue'
import UserMenu from '../components/UserMenu.vue'
import { loadOrganizations, organizations } from '../organizations'
import { platform } from '../platform'
import { countryOptions } from '../options'

const router = useRouter()
const loading = ref(true)
const creating = ref(false)
const form = reactive({ name: '', country: 'BE' })

onMounted(async () => {
  await loadOrganizations(true).catch(() => [])
  loading.value = false
})

const create = useAsync(async () => {
  const organization = (await api.post<Item<Organization>>('/organizations', form)).data
  await loadOrganizations(true)
  creating.value = false
  await router.push({ name: 'dashboard', params: { org: organization.id } })
})
</script>

<template>
  <div class="min-h-dvh bg-slate-50">
    <header class="border-b border-slate-200 bg-white">
      <div class="mx-auto flex max-w-4xl items-center justify-between gap-4 px-4 py-4">
        <BrandMark subtitle="Organizer Portal" />
        <div class="w-64"><UserMenu /></div>
      </div>
    </header>
    <main class="mx-auto max-w-4xl px-4 py-10">
      <div class="mb-6 flex flex-wrap items-end justify-between gap-4">
        <div>
          <h1 class="text-2xl font-semibold tracking-tight">Kies een organisatie</h1>
          <p class="mt-1 text-sm text-slate-500">Je kan lid zijn van meerdere organisaties. Elke organisatie ziet enkel haar eigen gegevens.</p>
        </div>
        <UiButton v-if="platform.allow_organization_creation" icon="plus" @click="creating = true">Nieuwe organisatie</UiButton>
      </div>

      <div v-if="loading" class="flex justify-center py-16 text-slate-400"><UiSpinner :size="28" /></div>
      <UiCard v-else-if="organizations.length === 0" :padded="false">
        <UiEmptyState icon="building" title="Nog geen organisatie" description="Maak je organisatie aan of vraag een beheerder om je uit te nodigen.">
          <UiButton v-if="platform.allow_organization_creation" icon="plus" @click="creating = true">Organisatie aanmaken</UiButton>
        </UiEmptyState>
      </UiCard>
      <ul v-else class="grid gap-4 sm:grid-cols-2">
        <li v-for="item in organizations" :key="item.organization.id">
          <RouterLink
            :to="{ name: 'dashboard', params: { org: item.organization.id } }"
            class="flex items-center gap-4 rounded-xl border border-slate-200 bg-white p-4 shadow-sm transition hover:border-slate-300 hover:shadow"
          >
            <UiAvatar :name="item.organization.name" :src="item.organization.branding?.logo_url" size="lg" square />
            <div class="min-w-0 flex-1">
              <p class="truncate font-semibold text-slate-900">{{ item.organization.name }}</p>
              <p class="truncate text-sm text-slate-500">{{ roleLabel(item.membership.role) }}</p>
              <div class="mt-2 flex flex-wrap gap-1.5">
                <UiBadge :tone="item.organization.status === 'active' ? 'success' : 'warning'">{{ organizationStatusLabels[item.organization.status] }}</UiBadge>
                <UiBadge v-if="item.membership.status !== 'active'" tone="danger">{{ membershipStatusLabels[item.membership.status] }}</UiBadge>
              </div>
            </div>
            <UiIcon name="chevron-right" class="text-slate-400" />
          </RouterLink>
        </li>
      </ul>
    </main>

    <UiModal v-model:open="creating" title="Nieuwe organisatie" description="Je wordt automatisch organisatiebeheerder.">
      <form id="create-org" class="space-y-4" novalidate @submit.prevent="create.run()">
        <UiAlert v-if="create.message.value" tone="danger">{{ create.message.value }}</UiAlert>
        <UiInput v-model="form.name" label="Naam van de organisatie" required autofocus :error="create.field('name')" />
        <UiSelect v-model="form.country" label="Land" :options="countryOptions" required :error="create.field('country')" />
      </form>
      <template #footer>
        <UiButton variant="secondary" @click="creating = false">Annuleren</UiButton>
        <UiButton type="submit" form="create-org" :loading="create.loading.value">Aanmaken</UiButton>
      </template>
    </UiModal>
  </div>
</template>
