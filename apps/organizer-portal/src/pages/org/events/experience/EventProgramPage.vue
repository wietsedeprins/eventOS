<script setup lang="ts">
import { computed, inject, onMounted, ref } from 'vue'
import { errorMessage, type Item } from '@eventos/web-core'
import { UiAlert, UiBadge, UiButton, UiCard, UiEmptyState, UiFileDrop, UiInput, UiModal, UiSelect, UiSpinner, UiSwitch, useAsync, useConfirm, useToast } from '@eventos/web-ui'
import { api } from '../../../../api'
import { eventContextKey } from '../eventContext'
import TranslatedField from './TranslatedField.vue'
import { useLocales } from './useLocales'
import { cleanTranslated, formatDay, formatTime, groupByDay, pick, utcToZoned, zonedToUtc, type Artist, type Performance, type Program, type PushNotification, type Stage, type Translated } from './experience'

const props = defineProps<{ org: string; event: string }>()
const context = inject(eventContextKey)!
const toast = useToast()
const { confirm } = useConfirm()
const base = computed(() => `/organizations/${props.org}/events/${props.event}`)
const canManage = computed(() => context.event.value?.abilities?.manage_content ?? false)
const { locales, defaultLocale, load: loadLocales } = useLocales()

const program = ref<Program | null>(null)
const loadError = ref<string | null>(null)
const tz = computed(() => program.value?.event.timezone ?? 'Europe/Brussels')
const stageById = computed(() => new Map((program.value?.stages ?? []).map((s) => [s.id, s])))
const artistById = computed(() => new Map((program.value?.artists ?? []).map((a) => [a.id, a])))
const days = computed(() => groupByDay(program.value?.performances ?? [], tz.value))
const performanceCount = (artist: Artist) => program.value?.performances.filter((p) => p.artist === artist.id).length ?? 0

async function load(): Promise<void> {
  try {
    await loadLocales(props.org, props.event)
    program.value = (await api.get<Item<Program>>(`${base.value}/program`)).data
    loadError.value = null
  } catch (e) {
    loadError.value = errorMessage(e)
  }
}
onMounted(load)

async function remove(kind: 'stages' | 'artists' | 'performances', id: string, title: string): Promise<void> {
  const { confirmed } = await confirm({ title: `${title} verwijderen?`, message: 'Dit verdwijnt uit de bezoekersapp bij de volgende synchronisatie.', confirmLabel: 'Verwijderen', tone: 'danger' })
  if (!confirmed) return
  try {
    await api.delete(`${base.value}/${kind}/${id}`)
    toast.success('Verwijderd.')
    await load()
  } catch (e) {
    toast.error(errorMessage(e))
  }
}

// --- Stage form ---------------------------------------------------------------------
const stageOpen = ref(false)
const stageEditing = ref<Stage | null>(null)
const stageForm = ref<{ name: Translated; description: Translated; color: string }>({ name: {}, description: {}, color: '#4F46E5' })
function openStage(stage: Stage | null = null): void {
  stageEditing.value = stage
  stageForm.value = { name: { ...(stage?.name ?? {}) }, description: { ...(stage?.description ?? {}) }, color: stage?.color ?? '#4F46E5' }
  stageOpen.value = true
}
const saveStage = useAsync(async () => {
  const body = { name: cleanTranslated(stageForm.value.name, locales.value), description: cleanTranslated(stageForm.value.description, locales.value), color: stageForm.value.color }
  if (stageEditing.value) await api.patch(`${base.value}/stages/${stageEditing.value.id}`, body)
  else await api.post(`${base.value}/stages`, { ...body, sort_order: (program.value?.stages.length ?? 0) * 10 })
  stageOpen.value = false
  toast.success('Podium opgeslagen.')
  await load()
})

// --- Artist form --------------------------------------------------------------------
const artistOpen = ref(false)
const artistEditing = ref<Artist | null>(null)
const artistForm = ref({ name: '', bio: {} as Translated, genre: '', country: '', website: '', instagram: '', spotify: '', youtube: '', published: true })
function openArtist(artist: Artist | null = null): void {
  artistEditing.value = artist
  artistForm.value = {
    name: artist?.name ?? '', bio: { ...(artist?.bio ?? {}) }, genre: artist?.genre ?? '', country: artist?.country ?? '',
    website: artist?.links.website ?? '', instagram: artist?.links.instagram ?? '', spotify: artist?.links.spotify ?? '', youtube: artist?.links.youtube ?? '',
    published: artist?.published ?? true,
  }
  artistOpen.value = true
}
const saveArtist = useAsync(async () => {
  const f = artistForm.value
  const body = {
    name: f.name, bio: cleanTranslated(f.bio, locales.value), genre: f.genre || null, country: f.country || null, published: f.published,
    links: { website: f.website || null, instagram: f.instagram || null, spotify: f.spotify || null, youtube: f.youtube || null },
  }
  const saved = artistEditing.value
    ? (await api.patch<Item<Artist>>(`${base.value}/artists/${artistEditing.value.id}`, body)).data
    : (await api.post<Item<Artist>>(`${base.value}/artists`, body)).data
  artistEditing.value = saved
  toast.success('Artiest opgeslagen.')
  await load()
})
async function uploadImage(file: File): Promise<void> {
  if (!artistEditing.value) return
  const body = new FormData()
  body.append('image', file)
  try {
    artistEditing.value = (await api.post<Item<Artist>>(`${base.value}/artists/${artistEditing.value.id}/image`, body)).data
    toast.success('Foto geüpload.')
    await load()
  } catch (e) {
    toast.error(errorMessage(e))
  }
}

// --- Performance form ---------------------------------------------------------------
const perfOpen = ref(false)
const perfEditing = ref<Performance | null>(null)
const perfForm = ref({ artist: '', stage: '', starts_at: '', ends_at: '', title: {} as Translated, cancelled: false, notify: true })
function openPerformance(p: Performance | null = null): void {
  perfEditing.value = p
  const defaultStart = utcToZoned(program.value?.event.starts_at ?? new Date().toISOString(), tz.value)
  perfForm.value = {
    artist: p?.artist ?? program.value?.artists[0]?.id ?? '', stage: p?.stage ?? program.value?.stages[0]?.id ?? '',
    starts_at: p ? utcToZoned(p.starts_at, tz.value) : defaultStart, ends_at: p ? utcToZoned(p.ends_at, tz.value) : defaultStart,
    title: { ...(p?.title ?? {}) }, cancelled: p?.status === 'cancelled', notify: true,
  }
  perfOpen.value = true
}
const savePerformance = useAsync(async () => {
  const f = perfForm.value
  const body = {
    artist: f.artist, stage: f.stage, starts_at: zonedToUtc(f.starts_at, tz.value), ends_at: zonedToUtc(f.ends_at, tz.value),
    title: cleanTranslated(f.title, locales.value), status: f.cancelled ? 'cancelled' : 'scheduled',
  }
  if (perfEditing.value) {
    const result = (await api.patch<{ data: Performance & { push: PushNotification | null; push_error: { message: string } | null } }>(`${base.value}/performances/${perfEditing.value.id}`, { ...body, notify_favorites: f.notify })).data
    if (result.push) toast.success(`Optreden gewijzigd. ${result.push.recipients} bezoeker(s) met dit optreden als favoriet kregen een melding.`)
    else if (result.push_error) toast.error(`Optreden gewijzigd, maar geen melding verstuurd: ${result.push_error.message}`)
    else toast.success('Optreden opgeslagen.')
  } else {
    await api.post(`${base.value}/performances`, body)
    toast.success('Optreden toegevoegd.')
  }
  perfOpen.value = false
  await load()
})
const timingChanged = computed(() => {
  const p = perfEditing.value
  if (!p) return false
  const f = perfForm.value
  return f.stage !== p.stage || f.starts_at !== utcToZoned(p.starts_at, tz.value) || f.ends_at !== utcToZoned(p.ends_at, tz.value) || f.cancelled !== (p.status === 'cancelled')
})
const stageOptions = computed(() => (program.value?.stages ?? []).map((s) => ({ value: s.id, label: pick(s.name, defaultLocale.value) })))
const artistOptions = computed(() => (program.value?.artists ?? []).map((a) => ({ value: a.id, label: a.name })))
</script>

<template>
  <UiAlert v-if="loadError" tone="danger">{{ loadError }}</UiAlert>
  <div v-else-if="!program" class="flex justify-center py-20 text-slate-400"><UiSpinner :size="28" /></div>
  <div v-else class="space-y-6">
    <div class="grid gap-6 lg:grid-cols-2">
      <UiCard title="Podia" :description="`${program.stages.length} podia`" :padded="false">
        <template v-if="canManage" #actions><UiButton size="sm" icon="plus" @click="openStage()">Podium</UiButton></template>
        <UiEmptyState v-if="!program.stages.length" title="Nog geen podia" description="Voeg eerst de podia toe, daarna de artiesten en optredens." icon="calendar" />
        <ul v-else class="divide-y divide-slate-100">
          <li v-for="s in program.stages" :key="s.id" class="flex items-center gap-3 px-5 py-3">
            <span class="size-3 shrink-0 rounded-full" :style="{ background: s.color ?? '#94A3B8' }" aria-hidden="true" />
            <span class="flex-1 font-medium text-slate-900">{{ pick(s.name, defaultLocale) }}</span>
            <template v-if="canManage">
              <UiButton size="sm" variant="ghost" icon="pencil" :aria-label="`${pick(s.name, defaultLocale)} bewerken`" @click="openStage(s)" />
              <UiButton size="sm" variant="ghost" icon="trash" :aria-label="`${pick(s.name, defaultLocale)} verwijderen`" @click="remove('stages', s.id, 'Podium')" />
            </template>
          </li>
        </ul>
      </UiCard>

      <UiCard title="Artiesten" :description="`${program.artists.length} artiesten`" :padded="false">
        <template v-if="canManage" #actions><UiButton size="sm" icon="plus" @click="openArtist()">Artiest</UiButton></template>
        <UiEmptyState v-if="!program.artists.length" title="Nog geen artiesten" icon="users" />
        <ul v-else class="max-h-96 divide-y divide-slate-100 overflow-y-auto">
          <li v-for="a in program.artists" :key="a.id" class="flex items-center gap-3 px-5 py-3">
            <img v-if="a.image_url" :src="a.image_url" alt="" class="size-9 rounded-full object-cover" />
            <span v-else class="flex size-9 items-center justify-center rounded-full bg-slate-100 text-xs font-semibold text-slate-500" aria-hidden="true">{{ a.name.slice(0, 2).toUpperCase() }}</span>
            <div class="min-w-0 flex-1">
              <p class="truncate font-medium text-slate-900">{{ a.name }}</p>
              <p class="text-xs text-slate-500">{{ [a.genre, a.country].filter(Boolean).join(' · ') }} · {{ performanceCount(a) }} optreden(s)</p>
            </div>
            <UiBadge v-if="!a.published" tone="warning">Verborgen</UiBadge>
            <template v-if="canManage">
              <UiButton size="sm" variant="ghost" icon="pencil" :aria-label="`${a.name} bewerken`" @click="openArtist(a)" />
              <UiButton size="sm" variant="ghost" icon="trash" :aria-label="`${a.name} verwijderen`" @click="remove('artists', a.id, 'Artiest')" />
            </template>
          </li>
        </ul>
      </UiCard>
    </div>

    <UiCard title="Dagindeling" :description="`Tijden in ${tz}. Optredens na middernacht horen bij de vorige festivaldag (tot 06:00).`" :padded="false">
      <template v-if="canManage" #actions>
        <UiButton size="sm" icon="plus" :disabled="!program.stages.length || !program.artists.length" @click="openPerformance()">Optreden</UiButton>
      </template>
      <UiEmptyState v-if="!program.performances.length" title="Nog geen optredens" description="Plan artiesten op een podium en tijdstip." icon="clock" />
      <div v-for="d in days" :key="d.day">
        <h3 class="sticky top-0 border-y border-slate-100 bg-slate-50 px-5 py-2 text-sm font-semibold text-slate-700 first-letter:uppercase">{{ formatDay(d.day) }}</h3>
        <ul class="divide-y divide-slate-100">
          <li v-for="p in d.items" :key="p.id" class="flex flex-wrap items-center gap-3 px-5 py-3" :class="p.status === 'cancelled' ? 'opacity-60' : ''">
            <span class="w-28 font-mono text-sm text-slate-700 tabular-nums">{{ formatTime(p.starts_at, tz) }}–{{ formatTime(p.ends_at, tz) }}</span>
            <span class="size-2.5 rounded-full" :style="{ background: stageById.get(p.stage)?.color ?? '#94A3B8' }" aria-hidden="true" />
            <span class="w-36 truncate text-sm text-slate-600">{{ pick(stageById.get(p.stage)?.name, defaultLocale) }}</span>
            <span class="min-w-0 flex-1 font-medium text-slate-900" :class="p.status === 'cancelled' ? 'line-through' : ''">
              {{ artistById.get(p.artist)?.name }}<span v-if="pick(p.title, defaultLocale)" class="font-normal text-slate-500"> · {{ pick(p.title, defaultLocale) }}</span>
            </span>
            <UiBadge v-if="p.status === 'cancelled'" tone="danger">Geannuleerd</UiBadge>
            <UiBadge v-else-if="p.changed_at" tone="warning">Gewijzigd</UiBadge>
            <template v-if="canManage">
              <UiButton size="sm" variant="ghost" icon="pencil" :aria-label="`Optreden ${artistById.get(p.artist)?.name} bewerken`" @click="openPerformance(p)" />
              <UiButton size="sm" variant="ghost" icon="trash" :aria-label="`Optreden ${artistById.get(p.artist)?.name} verwijderen`" @click="remove('performances', p.id, 'Optreden')" />
            </template>
          </li>
        </ul>
      </div>
    </UiCard>

    <!-- Stage -->
    <UiModal v-model:open="stageOpen" :title="stageEditing ? 'Podium bewerken' : 'Nieuw podium'">
      <form id="stage-form" class="space-y-4" @submit.prevent="saveStage.run()">
        <UiAlert v-if="saveStage.message.value" tone="danger">{{ saveStage.message.value }}</UiAlert>
        <TranslatedField v-model="stageForm.name" label="Naam" required :maxlength="60" :locales :default-locale="defaultLocale" :error="saveStage.field('name')" />
        <TranslatedField v-model="stageForm.description" label="Beschrijving" multiline :rows="3" :maxlength="500" :locales :default-locale="defaultLocale" />
        <div>
          <label for="stage-color" class="block text-sm font-medium text-slate-700">Kleur in het programma</label>
          <input id="stage-color" v-model="stageForm.color" type="color" class="mt-1.5 h-10 w-20 rounded border border-slate-300" />
        </div>
      </form>
      <template #footer>
        <UiButton variant="secondary" @click="stageOpen = false">Annuleren</UiButton>
        <UiButton type="submit" form="stage-form" :loading="saveStage.loading.value">Opslaan</UiButton>
      </template>
    </UiModal>

    <!-- Artist -->
    <UiModal v-model:open="artistOpen" :title="artistEditing ? 'Artiest bewerken' : 'Nieuwe artiest'" size="lg">
      <form id="artist-form" class="space-y-4" @submit.prevent="saveArtist.run()">
        <UiAlert v-if="saveArtist.message.value" tone="danger">{{ saveArtist.message.value }}</UiAlert>
        <UiInput v-model="artistForm.name" label="Naam" required maxlength="120" :error="saveArtist.field('name')" />
        <div class="grid gap-4 sm:grid-cols-2">
          <UiInput v-model="artistForm.genre" label="Genre" maxlength="80" />
          <UiInput v-model="artistForm.country" label="Land (ISO-code)" maxlength="2" placeholder="BE" :error="saveArtist.field('country')" />
        </div>
        <TranslatedField v-model="artistForm.bio" label="Biografie" multiline :rows="5" :maxlength="4000" :locales :default-locale="defaultLocale" :error="saveArtist.field('bio')" />
        <div class="grid gap-4 sm:grid-cols-2">
          <UiInput v-model="artistForm.website" type="url" label="Website" :error="saveArtist.field('links.website')" />
          <UiInput v-model="artistForm.instagram" type="url" label="Instagram" :error="saveArtist.field('links.instagram')" />
          <UiInput v-model="artistForm.spotify" type="url" label="Spotify" :error="saveArtist.field('links.spotify')" />
          <UiInput v-model="artistForm.youtube" type="url" label="YouTube" :error="saveArtist.field('links.youtube')" />
        </div>
        <UiSwitch v-model="artistForm.published" label="Zichtbaar in de app" description="Verborgen artiesten en hun optredens verschijnen niet in de app." />
        <div v-if="artistEditing" class="flex items-center gap-4">
          <img v-if="artistEditing.image_url" :src="artistEditing.image_url" :alt="`Foto van ${artistEditing.name}`" class="size-20 rounded-lg object-cover" />
          <div class="flex-1"><UiFileDrop :accept="['image/png', 'image/jpeg', 'image/webp']" :max-bytes="6 * 1024 * 1024" label="Foto (PNG, JPG of WebP, max 6 MB)" @select="uploadImage" @reject="toast.error($event)" /></div>
        </div>
        <p v-else class="text-xs text-slate-500">Na het opslaan kan je een foto toevoegen.</p>
      </form>
      <template #footer>
        <UiButton variant="secondary" @click="artistOpen = false">Sluiten</UiButton>
        <UiButton type="submit" form="artist-form" :loading="saveArtist.loading.value">Opslaan</UiButton>
      </template>
    </UiModal>

    <!-- Performance -->
    <UiModal v-model:open="perfOpen" :title="perfEditing ? 'Optreden bewerken' : 'Nieuw optreden'">
      <form id="perf-form" class="space-y-4" @submit.prevent="savePerformance.run()">
        <UiAlert v-if="savePerformance.message.value" tone="danger">{{ savePerformance.message.value }}</UiAlert>
        <UiSelect v-model="perfForm.artist" label="Artiest" required :options="artistOptions" />
        <UiSelect v-model="perfForm.stage" label="Podium" required :options="stageOptions" />
        <div class="grid gap-4 sm:grid-cols-2">
          <UiInput v-model="perfForm.starts_at" type="datetime-local" label="Begin" required :hint="tz" :error="savePerformance.field('starts_at')" />
          <UiInput v-model="perfForm.ends_at" type="datetime-local" label="Einde" required :error="savePerformance.field('ends_at')" />
        </div>
        <TranslatedField v-model="perfForm.title" label="Ondertitel (optioneel)" hint="Bijvoorbeeld: DJ-set, akoestisch" :maxlength="80" :locales :default-locale="defaultLocale" />
        <template v-if="perfEditing">
          <UiSwitch v-model="perfForm.cancelled" label="Geannuleerd" description="Blijft zichtbaar in de app, doorstreept." />
          <UiSwitch v-if="timingChanged" v-model="perfForm.notify" label="Bezoekers met dit optreden als favoriet verwittigen" description="Pushmelding in hun eigen taal." />
        </template>
      </form>
      <template #footer>
        <UiButton variant="secondary" @click="perfOpen = false">Annuleren</UiButton>
        <UiButton type="submit" form="perf-form" :loading="savePerformance.loading.value">Opslaan</UiButton>
      </template>
    </UiModal>
  </div>
</template>
