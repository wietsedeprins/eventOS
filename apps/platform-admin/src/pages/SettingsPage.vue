<script setup lang="ts">
import { onMounted, reactive, ref } from 'vue'
import { errorMessage, type Item, type PlatformSettings } from '@eventos/web-core'
import { UiAlert, UiButton, UiCard, UiInput, UiPageHeader, UiSpinner, UiSwitch, UiTextarea, useAsync, useToast } from '@eventos/web-ui'
import { api } from '../api'

const toast = useToast()
const loaded = ref(false)
const error = ref<string | null>(null)
const form = reactive<PlatformSettings>({
  platform_name: '',
  support_email: null,
  allow_registration: true,
  allow_organization_creation: true,
  announcement: null,
})

onMounted(async () => {
  try {
    Object.assign(form, (await api.get<Item<PlatformSettings>>('/admin/settings')).data)
    loaded.value = true
  } catch (e) {
    error.value = errorMessage(e)
  }
})

const save = useAsync(async () => {
  const response = await api.patch<Item<PlatformSettings>>('/admin/settings', {
    ...form,
    support_email: form.support_email || null,
    announcement: form.announcement?.trim() || null,
  })
  Object.assign(form, response.data)
  toast.success('Platforminstellingen bewaard.')
})
</script>

<template>
  <div>
    <UiPageHeader title="Platforminstellingen" description="Gelden voor het hele platform. Elke wijziging wordt gelogd." />

    <UiAlert v-if="error" tone="danger">{{ error }}</UiAlert>
    <div v-else-if="!loaded" class="flex justify-center py-20 text-slate-400"><UiSpinner :size="28" /></div>

    <form v-else class="max-w-3xl space-y-6" novalidate @submit.prevent="save.run()">
      <UiAlert v-if="save.message.value" tone="danger">{{ save.message.value }}</UiAlert>

      <UiCard title="Algemeen">
        <div class="grid gap-4 sm:grid-cols-2">
          <UiInput v-model="form.platform_name" label="Platformnaam" required :error="save.field('platform_name')" />
          <UiInput v-model="form.support_email" label="Support-e-mailadres" type="email" :error="save.field('support_email')" />
        </div>
      </UiCard>

      <UiCard title="Toegang" description="Bepaalt wat nieuwe bezoekers zelf kunnen doen in het Organizer Portal.">
        <div class="space-y-4">
          <UiSwitch v-model="form.allow_registration" label="Zelfregistratie toestaan" description="Uit: alleen wie uitgenodigd wordt, kan een account aanmaken." />
          <UiSwitch v-model="form.allow_organization_creation" label="Organisaties zelf laten aanmaken" description="Uit: alleen platformbeheerders maken nieuwe organisaties aan." />
        </div>
      </UiCard>

      <UiCard title="Mededeling" description="Wordt bovenaan het Organizer Portal getoond, bv. bij gepland onderhoud.">
        <UiTextarea v-model="form.announcement" label="Tekst" :rows="3" hint="Maximaal 280 tekens. Leeg laten om geen mededeling te tonen." :error="save.field('announcement')" />
      </UiCard>

      <div class="flex justify-end">
        <UiButton type="submit" :loading="save.loading.value">Instellingen bewaren</UiButton>
      </div>
    </form>
  </div>
</template>
