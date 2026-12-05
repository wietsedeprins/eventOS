<script setup lang="ts">
import { computed, onMounted, reactive, ref } from 'vue'
import { useRouter } from 'vue-router'
import { brandedAppStatusLabels, errorMessage, ModuleKey, Permission, type BrandedApp, type EventSummary, type Item, type Paginated } from '@eventos/web-core'
import { UiAlert, UiButton, UiCard, UiEmptyState, UiInput, UiModal, UiPageHeader, UiSelect, UiSpinner, UiStatusBadge, useAsync } from '@eventos/web-ui'
import { api } from '../../../api'
import { can, hasModule } from '../../../organizations'

const props = defineProps<{ org: string }>()
const router = useRouter()
const apps = ref<BrandedApp[] | null>(null)
const events = ref<EventSummary[]>([])
const error = ref<string | null>(null)
const creating = ref(false)
const form = reactive({ app_name: '', store_name: '', event_id: '' })
const editable = computed(() => can(Permission.OrganizationUpdate) && hasModule(ModuleKey.BrandedApp))
const eventOptions = computed(() => [{ value: '', label: 'Alle evenementen van de organisatie' }, ...events.value.map((e) => ({ value: e.id, label: e.name }))])

onMounted(async () => {
  try {
    apps.value = (await api.get<{ data: BrandedApp[] }>(`/organizations/${props.org}/apps`)).data
    events.value = (await api.get<Paginated<EventSummary>>(`/organizations/${props.org}/events`, { limit: 100 }).catch(() => ({ data: [] as EventSummary[] }) as Paginated<EventSummary>)).data
  } catch (e) {
    error.value = errorMessage(e)
  }
})

const create = useAsync(async () => {
  const app = (await api.post<Item<BrandedApp>>(`/organizations/${props.org}/apps`, {
    app_name: form.app_name.trim(), store_name: form.store_name.trim() || null, event_id: form.event_id || null,
  })).data
  await router.push({ name: 'app', params: { org: props.org, app: app.id } })
})
</script>

<template>
  <div>
    <UiPageHeader title="Eigen app" description="Je eigen bezoekersapp in de App Store en Google Play, met je naam, icoon en kleuren. EventOS bouwt en publiceert ze voor je.">
      <template #actions>
        <UiButton v-if="editable" icon="plus" @click="creating = true">Nieuwe app</UiButton>
      </template>
    </UiPageHeader>

    <UiCard class="mb-6" title="Centrale app of eigen app?">
      <div class="grid gap-4 text-sm text-slate-600 md:grid-cols-2">
        <div>
          <p class="font-medium text-slate-900">De EventOS-app (standaard)</p>
          <p>Bezoekers zoeken je evenement op in de centrale EventOS-app. Je branding verschijnt zodra ze je evenement openen. Geen storeprocedure nodig.</p>
        </div>
        <div>
          <p class="font-medium text-slate-900">Een eigen app</p>
          <p>Een aparte app met je naam en icoon, vergrendeld op je organisatie of één evenement. Publicatie in de stores duurt doorgaans één tot twee weken.</p>
        </div>
      </div>
    </UiCard>

    <UiAlert v-if="!hasModule(ModuleKey.BrandedApp)" tone="info" class="mb-6">Een eigen app hoort bij de module Eigen app. Bekijk je abonnement of neem contact op met EventOS.</UiAlert>
    <UiAlert v-if="error" tone="danger">{{ error }}</UiAlert>
    <div v-else-if="!apps" class="flex justify-center py-20 text-slate-400"><UiSpinner :size="28" /></div>
    <UiEmptyState v-else-if="apps.length === 0" icon="smartphone" title="Nog geen eigen app" description="Maak een app aan, voeg een icoon toe en vraag ze aan." />
    <div v-else class="grid gap-4 md:grid-cols-2">
      <RouterLink v-for="a in apps" :key="a.id" :to="{ name: 'app', params: { org, app: a.id } }" class="flex items-center gap-4 rounded-2xl border border-slate-200 bg-white p-4 shadow-sm transition hover:border-brand">
        <div class="flex size-14 shrink-0 items-center justify-center overflow-hidden rounded-[22%] border border-slate-200 bg-slate-50">
          <img v-if="a.icon_url" :src="a.icon_url" alt="" class="size-full object-cover" />
        </div>
        <div class="min-w-0 flex-1">
          <p class="truncate font-semibold">{{ a.app_name }}</p>
          <p class="truncate text-sm text-slate-500">{{ a.event ? a.event.name : 'Hele organisatie' }}</p>
        </div>
        <UiStatusBadge :status="a.status" :labels="brandedAppStatusLabels" />
      </RouterLink>
    </div>

    <UiModal v-model:open="creating" title="Nieuwe app">
      <form id="create-app" class="space-y-4" novalidate @submit.prevent="create.run()">
        <UiAlert v-if="create.message.value" tone="danger">{{ create.message.value }}</UiAlert>
        <UiInput v-model="form.app_name" label="Naam onder het icoon" maxlength="30" hint="Maximaal 30 tekens, bv. Rockfest." required :error="create.field('app_name')" />
        <UiInput v-model="form.store_name" label="Naam in de store" maxlength="50" hint="Optioneel, bv. Rockfest – Officiële app." :error="create.field('store_name')" />
        <UiSelect v-model="form.event_id" label="Voor" :options="eventOptions" :error="create.field('event_id')" />
      </form>
      <template #footer>
        <UiButton variant="secondary" @click="creating = false">Annuleren</UiButton>
        <UiButton type="submit" form="create-app" :loading="create.loading.value">Aanmaken</UiButton>
      </template>
    </UiModal>
  </div>
</template>
