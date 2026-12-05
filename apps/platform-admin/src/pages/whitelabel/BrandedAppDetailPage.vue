<script setup lang="ts">
import { computed, onMounted, reactive, ref } from 'vue'
import { brandedAppStatusLabels, errorMessage, formatDateTime, releaseStatusLabels, type BrandedApp, type BrandedAppRelease } from '@eventos/web-core'
import { UiAlert, UiButton, UiCard, UiInput, UiModal, UiPageHeader, UiSelect, UiSpinner, UiStatusBadge, useAsync, useToast } from '@eventos/web-ui'
import { api } from '../../api'

const props = defineProps<{ id: string }>()
const toast = useToast()
const app = ref<BrandedApp | null>(null)
const error = ref<string | null>(null)
const url = computed(() => `/admin/apps/${props.id}`)

/** Mirror of BrandedApp::TRANSITIONS (the API checks again). */
const transitions: Record<string, string[]> = {
  requested: ['in_progress', 'draft', 'retired'],
  in_progress: ['in_review', 'requested', 'suspended', 'retired'],
  in_review: ['live', 'in_progress', 'suspended', 'retired'],
  live: ['in_progress', 'suspended', 'retired'],
  suspended: ['in_progress', 'live', 'retired'],
  draft: ['retired'],
  retired: [],
}
const needsReason = ['suspended', 'retired', 'draft']

const ids = reactive({ ios_bundle_id: '', android_application_id: '', publisher: 'eventos' })
function apply(next: BrandedApp): void {
  app.value = next
  Object.assign(ids, { ios_bundle_id: next.ios_bundle_id ?? '', android_application_id: next.android_application_id ?? '', publisher: next.publisher })
}
onMounted(async () => {
  try {
    apply((await api.get<{ data: BrandedApp }>(url.value)).data)
  } catch (e) {
    error.value = errorMessage(e)
  }
})

const suggest = () => {
  if (!app.value) return
  ids.ios_bundle_id ||= `app.eventos.${app.value.key}`
  ids.android_application_id ||= `app.eventos.${app.value.key}`
}

const saveIds = useAsync(async () => {
  apply((await api.patch<{ data: BrandedApp }>(url.value, {
    ios_bundle_id: ids.ios_bundle_id || null, android_application_id: ids.android_application_id || null, publisher: ids.publisher,
  })).data)
  toast.success('Store-gegevens opgeslagen.')
})

const statusTarget = ref<string | null>(null)
const statusReason = ref('')
const changeStatus = useAsync(async () => {
  apply((await api.post<{ data: BrandedApp }>(`${url.value}/status`, { status: statusTarget.value, reason: statusReason.value || null })).data)
  statusTarget.value = null
  statusReason.value = ''
  toast.success('Status gewijzigd.')
})

const releaseOpen = ref(false)
const release = reactive({ platform: 'ios', version: '', build_number: '', track: 'beta', source_commit: '', ci_run_url: '', notes: '' })
function newRelease(platform: 'ios' | 'android'): void {
  const last = app.value?.releases?.find((r) => r.platform === platform)
  Object.assign(release, { platform, version: last?.version ?? '1.0.0', build_number: String((last?.build_number ?? 0) + 1), track: 'beta', source_commit: '', ci_run_url: '', notes: '' })
  releaseOpen.value = true
}
const saveRelease = useAsync(async () => {
  await api.post(`${url.value}/releases`, {
    ...release, build_number: Number(release.build_number),
    source_commit: release.source_commit || null, ci_run_url: release.ci_run_url || null, notes: release.notes || null,
  })
  releaseOpen.value = false
  apply((await api.get<{ data: BrandedApp }>(url.value)).data)
  toast.success('Release geregistreerd.')
})

async function setReleaseStatus(r: BrandedAppRelease, status: string): Promise<void> {
  try {
    await api.patch(`${url.value}/releases/${r.id}`, { status })
    apply((await api.get<{ data: BrandedApp }>(url.value)).data)
  } catch (e) {
    toast.error(errorMessage(e))
  }
}

async function downloadManifest(): Promise<void> {
  try {
    const manifest = (await api.get<{ data: unknown }>(`${url.value}/manifest`)).data
    const blob = new Blob([JSON.stringify(manifest, null, 2)], { type: 'application/json' })
    const a = document.createElement('a')
    a.href = URL.createObjectURL(blob)
    a.download = `brand-${app.value?.key}.json`
    a.click()
    URL.revokeObjectURL(a.href)
  } catch (e) {
    toast.error(errorMessage(e))
  }
}

const releaseStatusOptions = Object.entries(releaseStatusLabels).map(([value, label]) => ({ value, label }))
</script>

<template>
  <div>
    <UiAlert v-if="error" tone="danger">{{ error }}</UiAlert>
    <div v-else-if="!app" class="flex justify-center py-20 text-slate-400"><UiSpinner :size="28" /></div>
    <template v-else>
      <UiPageHeader :title="app.app_name" :description="`${app.organization?.name} · ${app.event ? 'vergrendeld op ' + app.event.name : 'hele organisatie'} · flavour ${app.key}`">
        <template #badge><UiStatusBadge :status="app.status" :labels="brandedAppStatusLabels" /></template>
        <template #actions>
          <UiButton variant="secondary" icon="external" @click="downloadManifest">Build-manifest</UiButton>
          <UiButton v-if="app.organization" variant="ghost" :to="{ name: 'customer', params: { id: app.organization.id } }">Klant</UiButton>
        </template>
      </UiPageHeader>

      <div class="grid gap-6 lg:grid-cols-3">
        <div class="space-y-6 lg:col-span-2">
          <UiCard title="Levenscyclus">
            <p class="text-sm text-slate-600">Huidige status: <strong>{{ brandedAppStatusLabels[app.status] }}</strong><template v-if="app.status_reason"> — {{ app.status_reason }}</template></p>
            <div class="mt-4 flex flex-wrap gap-2">
              <UiButton v-for="t in transitions[app.status]" :key="t" size="sm" :variant="t === 'retired' || t === 'suspended' ? 'ghost' : 'secondary'" @click="statusTarget = t">→ {{ brandedAppStatusLabels[t as keyof typeof brandedAppStatusLabels] }}</UiButton>
            </div>
          </UiCard>

          <UiCard title="Releases" description="Register van store-builds. Het buildnummer stijgt per platform.">
            <template #footer>
              <div class="flex gap-2">
                <UiButton size="sm" variant="secondary" icon="plus" @click="newRelease('ios')">iOS-release</UiButton>
                <UiButton size="sm" variant="secondary" icon="plus" @click="newRelease('android')">Android-release</UiButton>
              </div>
            </template>
            <p v-if="!app.releases?.length" class="text-sm text-slate-500">Nog geen releases.</p>
            <table v-else class="w-full text-sm">
              <thead class="text-left text-xs uppercase text-slate-500"><tr><th class="py-1.5">Platform</th><th>Versie</th><th>Track</th><th>Commit</th><th class="text-right">Status</th></tr></thead>
              <tbody class="divide-y divide-slate-100">
                <tr v-for="r in app.releases" :key="r.id">
                  <td class="py-2">{{ r.platform === 'ios' ? 'iOS' : 'Android' }}</td>
                  <td>{{ r.version }} ({{ r.build_number }})</td>
                  <td>{{ r.track }}</td>
                  <td class="font-mono text-xs"><a v-if="r.ci_run_url" :href="r.ci_run_url" target="_blank" rel="noopener noreferrer" class="text-brand hover:underline">{{ r.source_commit?.slice(0, 7) ?? 'CI' }}</a><template v-else>{{ r.source_commit?.slice(0, 7) ?? '—' }}</template></td>
                  <td class="text-right">
                    <select :value="r.status" class="rounded-md border border-slate-300 py-1 pl-2 pr-7 text-xs" :aria-label="`Status release ${r.version} (${r.build_number})`" @change="setReleaseStatus(r, ($event.target as HTMLSelectElement).value)">
                      <option v-for="o in releaseStatusOptions" :key="o.value" :value="o.value">{{ o.label }}</option>
                    </select>
                  </td>
                </tr>
              </tbody>
            </table>
          </UiCard>
        </div>

        <aside class="space-y-6">
          <UiCard title="Store-gegevens" description="Toegekend door EventOS, nooit door de klant.">
            <form id="ids-form" class="space-y-3" @submit.prevent="saveIds.run()">
              <UiAlert v-if="saveIds.message.value" tone="danger">{{ saveIds.message.value }}</UiAlert>
              <UiInput v-model="ids.ios_bundle_id" label="iOS bundle-id" placeholder="app.eventos.rockfest" :error="saveIds.field('ios_bundle_id')" />
              <UiInput v-model="ids.android_application_id" label="Android application-id" placeholder="app.eventos.rockfest" :error="saveIds.field('android_application_id')" />
              <UiSelect v-model="ids.publisher" label="Store-account" :options="[{ value: 'eventos', label: 'EventOS publiceert' }, { value: 'organization', label: 'Account van de klant' }]" />
            </form>
            <template #footer>
              <div class="flex gap-2">
                <UiButton size="sm" variant="ghost" @click="suggest">Voorstel</UiButton>
                <UiButton size="sm" type="submit" form="ids-form" :loading="saveIds.loading.value">Opslaan</UiButton>
              </div>
            </template>
          </UiCard>
          <UiCard title="Merk">
            <div class="flex items-center gap-3">
              <img v-if="app.icon_url" :src="app.icon_url" alt="App-icoon" class="size-16 rounded-[22%] border border-slate-200 object-cover" />
              <div class="text-sm">
                <p>{{ app.store_name ?? app.app_name }}</p>
                <p v-if="app.splash_color" class="flex items-center gap-1 text-slate-500"><span class="inline-block size-3 rounded-full border" :style="{ background: app.splash_color }" />{{ app.splash_color }}</p>
              </div>
            </div>
            <p v-if="app.requested_at" class="mt-3 text-xs text-slate-500">Aangevraagd {{ formatDateTime(app.requested_at) }}</p>
          </UiCard>
        </aside>
      </div>

      <UiModal :open="statusTarget !== null" :title="`Status naar ${statusTarget ? brandedAppStatusLabels[statusTarget as keyof typeof brandedAppStatusLabels] : ''}`" @update:open="(v) => { if (!v) statusTarget = null }">
        <form id="status-form" @submit.prevent="changeStatus.run()">
          <UiAlert v-if="changeStatus.message.value" tone="danger" class="mb-3">{{ changeStatus.message.value }}</UiAlert>
          <UiInput v-model="statusReason" :label="statusTarget && needsReason.includes(statusTarget) ? 'Reden (verplicht, zichtbaar voor de klant)' : 'Toelichting (optioneel)'" maxlength="255" :error="changeStatus.field('reason')" />
        </form>
        <template #footer>
          <UiButton variant="secondary" @click="statusTarget = null">Annuleren</UiButton>
          <UiButton type="submit" form="status-form" :loading="changeStatus.loading.value">Wijzigen</UiButton>
        </template>
      </UiModal>

      <UiModal v-model:open="releaseOpen" :title="`Nieuwe ${release.platform === 'ios' ? 'iOS' : 'Android'}-release`">
        <form id="release-form" class="grid gap-3 sm:grid-cols-2" @submit.prevent="saveRelease.run()">
          <UiAlert v-if="saveRelease.message.value" tone="danger" class="sm:col-span-2">{{ saveRelease.message.value }}</UiAlert>
          <UiInput v-model="release.version" label="Versie" placeholder="1.4.0" :error="saveRelease.field('version')" />
          <UiInput v-model="release.build_number" label="Buildnummer" type="number" min="1" :error="saveRelease.field('build_number')" />
          <UiSelect v-model="release.track" label="Track" :options="[{ value: 'internal', label: 'Intern' }, { value: 'beta', label: 'Beta (TestFlight / interne test)' }, { value: 'production', label: 'Productie' }]" />
          <UiInput v-model="release.source_commit" label="Commit" placeholder="abc1234" :error="saveRelease.field('source_commit')" />
          <UiInput v-model="release.ci_run_url" label="CI-run (https)" class="sm:col-span-2" :error="saveRelease.field('ci_run_url')" />
          <UiInput v-model="release.notes" label="Notities" class="sm:col-span-2" maxlength="500" />
        </form>
        <template #footer>
          <UiButton variant="secondary" @click="releaseOpen = false">Annuleren</UiButton>
          <UiButton type="submit" form="release-form" :loading="saveRelease.loading.value">Registreren</UiButton>
        </template>
      </UiModal>
    </template>
  </div>
</template>
