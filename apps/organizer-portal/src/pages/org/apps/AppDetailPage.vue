<script setup lang="ts">
import { computed, onMounted, reactive, ref } from 'vue'
import { useRouter } from 'vue-router'
import { brandedAppStatusLabels, errorMessage, formatDateTime, Permission, releaseStatusLabels, type BrandedApp, type Item } from '@eventos/web-core'
import { UiAlert, UiButton, UiCard, UiColorInput, UiFileDrop, UiInput, UiPageHeader, UiSpinner, UiStatusBadge, UiSwitch, useAsync, useConfirm, useToast } from '@eventos/web-ui'
import { api } from '../../../api'
import { can } from '../../../organizations'

const props = defineProps<{ org: string; app: string }>()
const router = useRouter()
const toast = useToast()
const { confirm } = useConfirm()
const app = ref<BrandedApp | null>(null)
const error = ref<string | null>(null)
const uploading = ref(false)
const form = reactive({ app_name: '', store_name: '', ownSplash: false, splash_color: '#4F46E5' })
const url = computed(() => `/organizations/${props.org}/apps/${props.app}`)
const isDraft = computed(() => app.value?.status === 'draft')
const editable = computed(() => isDraft.value && can(Permission.OrganizationUpdate))

const steps = [
  { key: 'requested', label: 'Aangevraagd' },
  { key: 'in_progress', label: 'In productie' },
  { key: 'in_review', label: 'Bij de stores' },
  { key: 'live', label: 'Live' },
] as const
const stepIndex = computed(() => steps.findIndex((s) => s.key === app.value?.status))

function apply(next: BrandedApp): void {
  app.value = next
  Object.assign(form, { app_name: next.app_name, store_name: next.store_name ?? '', ownSplash: next.splash_color !== null, splash_color: next.splash_color ?? '#4F46E5' })
}

onMounted(async () => {
  try {
    apply((await api.get<Item<BrandedApp>>(url.value)).data)
  } catch (e) {
    error.value = errorMessage(e)
  }
})

const save = useAsync(async () => {
  apply((await api.patch<Item<BrandedApp>>(url.value, {
    app_name: form.app_name.trim(), store_name: form.store_name.trim() || null, splash_color: form.ownSplash ? form.splash_color : null,
  })).data)
  toast.success('App opgeslagen.')
})

const submit = useAsync(async () => {
  const { confirmed } = await confirm({
    title: 'App aanvragen?',
    message: 'EventOS bouwt en publiceert je app. Na de aanvraag kan je de gegevens niet meer zelf wijzigen.',
    confirmLabel: 'Aanvragen',
  })
  if (!confirmed) return
  apply((await api.post<Item<BrandedApp>>(`${url.value}/submit`)).data)
  toast.success('Je app is aangevraagd. We houden je op de hoogte.')
})

async function uploadIcon(file: File): Promise<void> {
  uploading.value = true
  const body = new FormData()
  body.append('image', file)
  try {
    apply((await api.post<Item<BrandedApp>>(`${url.value}/icon`, body)).data)
    toast.success('App-icoon geüpload.')
  } catch (e) {
    toast.error(errorMessage(e))
  } finally {
    uploading.value = false
  }
}

async function remove(): Promise<void> {
  const { confirmed } = await confirm({ title: 'App verwijderen?', message: 'Dit concept wordt definitief verwijderd.', confirmLabel: 'Verwijderen', tone: 'danger' })
  if (!confirmed) return
  try {
    await api.delete(url.value)
    await router.push({ name: 'apps', params: { org: props.org } })
  } catch (e) {
    toast.error(errorMessage(e))
  }
}
</script>

<template>
  <div>
    <UiAlert v-if="error" tone="danger">{{ error }}</UiAlert>
    <div v-else-if="!app" class="flex justify-center py-20 text-slate-400"><UiSpinner :size="28" /></div>
    <template v-else>
      <UiPageHeader :title="app.app_name" :description="app.event ? `Vergrendeld op ${app.event.name}` : 'Alle evenementen van je organisatie'">
        <template #badge><UiStatusBadge :status="app.status" :labels="brandedAppStatusLabels" /></template>
        <template #actions>
          <UiButton variant="secondary" icon="chevron-left" :to="{ name: 'apps', params: { org } }">Alle apps</UiButton>
        </template>
      </UiPageHeader>

      <div class="grid gap-6 lg:grid-cols-3">
        <div class="space-y-6 lg:col-span-2">
          <UiCard v-if="!isDraft" title="Voortgang">
            <ol class="flex flex-wrap gap-2">
              <li v-for="(s, i) in steps" :key="s.key" class="flex items-center gap-2 text-sm" :class="i <= stepIndex ? 'font-medium text-slate-900' : 'text-slate-400'">
                <span class="flex size-6 items-center justify-center rounded-full text-xs" :class="i <= stepIndex ? 'bg-brand text-white' : 'bg-slate-100'">{{ i + 1 }}</span>
                {{ s.label }}<span v-if="i < steps.length - 1" class="mx-1 text-slate-300" aria-hidden="true">→</span>
              </li>
            </ol>
            <UiAlert v-if="app.status === 'suspended' || app.status === 'retired'" tone="warning" class="mt-4">{{ brandedAppStatusLabels[app.status] }}<template v-if="app.status_reason">: {{ app.status_reason }}</template></UiAlert>
            <p v-if="app.requested_at" class="mt-3 text-xs text-slate-500">Aangevraagd op {{ formatDateTime(app.requested_at) }}</p>
          </UiCard>

          <UiCard title="Gegevens" :description="isDraft ? 'Je kan deze gegevens wijzigen tot je de app aanvraagt.' : 'Wijzigingen na de aanvraag lopen via EventOS.'">
            <form id="app-form" class="space-y-4" novalidate @submit.prevent="save.run()">
              <UiAlert v-if="save.message.value" tone="danger">{{ save.message.value }}</UiAlert>
              <fieldset :disabled="!editable" class="space-y-4">
                <UiInput v-model="form.app_name" label="Naam onder het icoon" maxlength="30" :error="save.field('app_name')" />
                <UiInput v-model="form.store_name" label="Naam in de store" maxlength="50" :error="save.field('store_name')" />
                <UiSwitch v-model="form.ownSplash" label="Eigen kleur voor het opstartscherm" description="Standaard de hoofdkleur van je branding." />
                <UiColorInput v-if="form.ownSplash" v-model="form.splash_color" label="Kleur opstartscherm" :error="save.field('splash_color')" />
              </fieldset>
            </form>
            <template v-if="editable" #footer>
              <div class="flex w-full flex-wrap justify-between gap-2">
                <UiButton variant="ghost" icon="trash" @click="remove">Verwijderen</UiButton>
                <UiButton type="submit" form="app-form" :loading="save.loading.value">Opslaan</UiButton>
              </div>
            </template>
          </UiCard>

          <UiCard v-if="app.releases?.length" title="Releases">
            <ul class="divide-y divide-slate-100 text-sm">
              <li v-for="r in app.releases" :key="r.id" class="flex flex-wrap items-center justify-between gap-2 py-2.5">
                <span><strong>{{ r.platform === 'ios' ? 'iOS' : 'Android' }}</strong> {{ r.version }} ({{ r.build_number }}) · {{ r.track }}</span>
                <UiStatusBadge :status="r.status" :labels="releaseStatusLabels" />
              </li>
            </ul>
          </UiCard>
        </div>

        <aside class="space-y-6">
          <UiCard title="App-icoon">
            <div class="flex flex-col items-center gap-4">
              <div class="flex size-28 items-center justify-center overflow-hidden rounded-[22%] border border-slate-200 bg-slate-50">
                <img v-if="app.icon_url" :src="app.icon_url" alt="App-icoon" class="size-full object-cover" />
                <span v-else class="text-xs text-slate-400">Geen icoon</span>
              </div>
              <p class="text-center text-xs text-slate-500">{{ app.has_own_icon ? 'Eigen icoon voor deze app.' : 'Het app-icoon uit je branding.' }}</p>
              <UiFileDrop v-if="editable" :accept="['image/png', 'image/jpeg', 'image/webp']" :max-bytes="4 * 1024 * 1024" :disabled="uploading" label="Eigen icoon (vierkant, ≥ 1024 px)" @select="uploadIcon" @reject="toast.error" />
            </div>
          </UiCard>

          <UiCard v-if="isDraft && can(Permission.OrganizationUpdate)" title="Aanvragen">
            <p class="text-sm text-slate-600">Klaar? Vraag de app aan. EventOS maakt de storevermeldingen aan, bouwt de app en houdt je hier op de hoogte.</p>
            <UiAlert v-if="submit.message.value" tone="danger" class="mt-3">{{ submit.message.value }}</UiAlert>
            <UiButton class="mt-4 w-full" icon="rocket" :loading="submit.loading.value" @click="submit.run()">App aanvragen</UiButton>
          </UiCard>

          <UiCard v-if="app.ios_bundle_id || app.android_application_id" title="Store-gegevens">
            <dl class="space-y-2 text-sm">
              <div v-if="app.ios_bundle_id"><dt class="text-slate-500">iOS</dt><dd class="font-mono text-xs">{{ app.ios_bundle_id }}</dd></div>
              <div v-if="app.android_application_id"><dt class="text-slate-500">Android</dt><dd class="font-mono text-xs">{{ app.android_application_id }}</dd></div>
            </dl>
          </UiCard>
        </aside>
      </div>
    </template>
  </div>
</template>
