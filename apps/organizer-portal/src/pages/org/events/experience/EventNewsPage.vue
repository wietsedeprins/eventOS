<script setup lang="ts">
import { computed, inject, onMounted, ref } from 'vue'
import { errorMessage, type Item } from '@eventos/web-core'
import { UiAlert, UiBadge, UiButton, UiCard, UiEmptyState, UiInput, UiModal, UiSpinner, UiStatCard, UiSwitch, useAsync, useConfirm, useToast } from '@eventos/web-ui'
import { api } from '../../../../api'
import { eventContextKey } from '../eventContext'
import TranslatedField from './TranslatedField.vue'
import { useLocales } from './useLocales'
import { cleanTranslated, pick, type NewsPost, type PushMeta, type PushNotification, type Translated } from './experience'

const props = defineProps<{ org: string; event: string }>()
const context = inject(eventContextKey)!
const toast = useToast()
const { confirm } = useConfirm()
const base = computed(() => `/organizations/${props.org}/events/${props.event}`)
const canManage = computed(() => context.event.value?.abilities?.manage_content ?? false)
const { locales, defaultLocale, load: loadLocales } = useLocales()

const news = ref<NewsPost[] | null>(null)
const pushes = ref<PushNotification[]>([])
const meta = ref<PushMeta | null>(null)
const loadError = ref<string | null>(null)

async function load(): Promise<void> {
  try {
    await loadLocales(props.org, props.event)
    const [n, p] = await Promise.all([
      api.get<{ data: NewsPost[] }>(`${base.value}/news`),
      api.get<{ data: PushNotification[]; meta: PushMeta }>(`${base.value}/push`),
    ])
    news.value = n.data
    pushes.value = p.data
    meta.value = p.meta
  } catch (e) {
    loadError.value = errorMessage(e)
  }
}
onMounted(load)

const statusLabel = { draft: 'Concept', published: 'Gepubliceerd', scheduled: 'Gepland' } as const
const statusTone = { draft: 'neutral', published: 'success', scheduled: 'info' } as const
const kindLabel = { news: 'Nieuws', program_change: 'Programmawijziging', announcement: 'Mededeling' } as const
const toLocalInput = (iso: string) => { const d = new Date(iso); return new Date(d.getTime() - d.getTimezoneOffset() * 60000).toISOString().slice(0, 16) }
const fmt = (iso: string | null) => (iso ? new Date(iso).toLocaleString('nl-BE', { dateStyle: 'medium', timeStyle: 'short' }) : '')

// --- News form ----------------------------------------------------------------------
const newsOpen = ref(false)
const editing = ref<NewsPost | null>(null)
const form = ref({ title: {} as Translated, body: {} as Translated, pinned: false, mode: 'now' as 'now' | 'draft' | 'schedule', at: '', push: false })
function openNews(post: NewsPost | null = null): void {
  editing.value = post
  form.value = {
    title: { ...(post?.title ?? {}) }, body: { ...(post?.body ?? {}) }, pinned: post?.pinned ?? false,
    mode: !post ? 'now' : post.status === 'draft' ? 'draft' : post.status === 'scheduled' ? 'schedule' : 'now',
    at: post?.status === 'scheduled' && post.published_at ? toLocalInput(post.published_at) : '', push: false,
  }
  newsOpen.value = true
}
const saveNews = useAsync(async () => {
  const f = form.value
  const publish = f.mode === 'schedule' ? new Date(f.at).toISOString() : f.mode
  const body = { title: cleanTranslated(f.title, locales.value), body: cleanTranslated(f.body, locales.value), pinned: f.pinned, publish, push: f.mode === 'now' && f.push }
  const saved = editing.value
    ? (await api.patch<Item<NewsPost>>(`${base.value}/news/${editing.value.id}`, body)).data
    : (await api.post<Item<NewsPost>>(`${base.value}/news`, body)).data
  newsOpen.value = false
  toast.success(saved.push && body.push ? `Bericht gepubliceerd en verstuurd naar ${saved.push.recipients} toestel(len).` : 'Bericht opgeslagen.')
  await load()
})
async function removeNews(post: NewsPost): Promise<void> {
  const { confirmed } = await confirm({ title: 'Bericht verwijderen?', message: pick(post.title, defaultLocale.value), confirmLabel: 'Verwijderen', tone: 'danger' })
  if (!confirmed) return
  try {
    await api.delete(`${base.value}/news/${post.id}`)
    await load()
  } catch (e) {
    toast.error(errorMessage(e))
  }
}

// --- Push announcement --------------------------------------------------------------
const pushOpen = ref(false)
const pushForm = ref({ title: {} as Translated, body: {} as Translated })
const sendPush = useAsync(async () => {
  const { confirmed } = await confirm({
    title: 'Pushmelding versturen?',
    message: `Alle ${meta.value?.news_subscribers ?? 0} volgers met nieuwsmeldingen aan krijgen deze melding meteen op hun toestel.`,
    confirmLabel: 'Versturen',
  })
  if (!confirmed) return
  const sent = (await api.post<Item<PushNotification>>(`${base.value}/push`, { title: cleanTranslated(pushForm.value.title, locales.value), body: cleanTranslated(pushForm.value.body, locales.value) })).data
  pushOpen.value = false
  pushForm.value = { title: {}, body: {} }
  toast.success(`Melding verstuurd naar ${sent.recipients} toestel(len).`)
  await load()
})
</script>

<template>
  <UiAlert v-if="loadError" tone="danger">{{ loadError }}</UiAlert>
  <div v-else-if="!news" class="flex justify-center py-20 text-slate-400"><UiSpinner :size="28" /></div>
  <div v-else class="space-y-6">
    <div v-if="meta" class="grid gap-4 sm:grid-cols-3">
      <UiStatCard label="Toestellen met meldingen" :value="String(meta.subscribers)" />
      <UiStatCard label="Volgen nieuws" :value="String(meta.news_subscribers)" />
      <UiStatCard label="Meldingen dit uur" :value="`${meta.sent_last_hour} / ${meta.limit_per_hour}`" />
    </div>

    <div class="grid gap-6 lg:grid-cols-3">
      <UiCard title="Nieuwsberichten" class="lg:col-span-2" :padded="false">
        <template v-if="canManage" #actions><UiButton size="sm" icon="plus" @click="openNews()">Bericht</UiButton></template>
        <UiEmptyState v-if="!news.length" title="Nog geen nieuws" description="Berichten verschijnen in het nieuwsoverzicht van de app." icon="mail" />
        <ul v-else class="divide-y divide-slate-100">
          <li v-for="post in news" :key="post.id" class="flex items-start gap-3 px-5 py-3">
            <div class="min-w-0 flex-1">
              <p class="font-medium text-slate-900"><span v-if="post.pinned" class="mr-1" aria-label="Vastgepind">📌</span>{{ pick(post.title, defaultLocale) }}</p>
              <p class="line-clamp-2 text-sm text-slate-600">{{ pick(post.body, defaultLocale) }}</p>
              <p class="mt-1 text-xs text-slate-500">
                {{ fmt(post.published_at) }}
                <template v-if="post.push"> · push naar {{ post.push.recipients }} toestel(len)</template>
              </p>
            </div>
            <UiBadge :tone="statusTone[post.status]">{{ statusLabel[post.status] }}</UiBadge>
            <template v-if="canManage">
              <UiButton size="sm" variant="ghost" icon="pencil" :aria-label="`${pick(post.title, defaultLocale)} bewerken`" @click="openNews(post)" />
              <UiButton size="sm" variant="ghost" icon="trash" :aria-label="`${pick(post.title, defaultLocale)} verwijderen`" @click="removeNews(post)" />
            </template>
          </li>
        </ul>
      </UiCard>

      <UiCard title="Pushmeldingen" :padded="false">
        <template v-if="canManage" #actions><UiButton size="sm" icon="mail" @click="pushOpen = true">Melding</UiButton></template>
        <UiEmptyState v-if="!pushes.length" title="Nog geen meldingen" icon="mail" />
        <ul v-else class="max-h-[32rem] divide-y divide-slate-100 overflow-y-auto">
          <li v-for="p in pushes" :key="p.id" class="px-5 py-3">
            <div class="flex items-center justify-between gap-2">
              <span class="text-xs font-semibold text-slate-500 uppercase">{{ kindLabel[p.kind] }}<template v-if="p.audience === 'favorites'"> · favorieten</template></span>
              <UiBadge :tone="p.status === 'failed' ? 'danger' : p.status === 'sent' ? 'success' : 'neutral'">{{ p.status === 'sent' ? 'Verstuurd' : p.status === 'failed' ? 'Mislukt' : 'In wachtrij' }}</UiBadge>
            </div>
            <p class="mt-1 text-sm font-medium text-slate-900">{{ pick(p.title, defaultLocale) }}</p>
            <p class="text-xs text-slate-500">{{ fmt(p.sent_at ?? p.created_at) }} · {{ p.delivered }}/{{ p.recipients }} afgeleverd<template v-if="p.failed"> · {{ p.failed }} mislukt</template></p>
          </li>
        </ul>
      </UiCard>
    </div>

    <UiModal v-model:open="newsOpen" :title="editing ? 'Bericht bewerken' : 'Nieuw bericht'" size="lg">
      <form id="news-form" class="space-y-4" @submit.prevent="saveNews.run()">
        <UiAlert v-if="saveNews.message.value" tone="danger">{{ saveNews.message.value }}</UiAlert>
        <TranslatedField v-model="form.title" label="Titel" required :maxlength="120" :locales :default-locale="defaultLocale" :error="saveNews.field('title')" />
        <TranslatedField v-model="form.body" label="Bericht" required multiline :rows="6" :maxlength="5000" :locales :default-locale="defaultLocale" :error="saveNews.field('body')" />
        <UiSwitch v-model="form.pinned" label="Vastpinnen bovenaan" />
        <fieldset class="space-y-2">
          <legend class="text-sm font-medium text-slate-700">Publicatie</legend>
          <label class="flex min-h-11 items-center gap-2 text-sm"><input v-model="form.mode" type="radio" value="now" class="size-4" /> Nu publiceren</label>
          <label class="flex min-h-11 items-center gap-2 text-sm"><input v-model="form.mode" type="radio" value="schedule" class="size-4" /> Inplannen</label>
          <UiInput v-if="form.mode === 'schedule'" v-model="form.at" type="datetime-local" label="Publiceren op" required :error="saveNews.field('publish')" />
          <label class="flex min-h-11 items-center gap-2 text-sm"><input v-model="form.mode" type="radio" value="draft" class="size-4" /> Concept bewaren</label>
        </fieldset>
        <UiSwitch v-if="form.mode === 'now' && !editing?.push" v-model="form.push" label="Ook als pushmelding versturen" :description="`Naar ${meta?.news_subscribers ?? 0} volgers met nieuwsmeldingen aan. Een bericht wordt maximaal één keer gepusht.`" />
      </form>
      <template #footer>
        <UiButton variant="secondary" @click="newsOpen = false">Annuleren</UiButton>
        <UiButton type="submit" form="news-form" :loading="saveNews.loading.value">Opslaan</UiButton>
      </template>
    </UiModal>

    <UiModal v-model:open="pushOpen" title="Pushmelding versturen" description="Korte mededeling naar alle volgers van dit evenement, in hun eigen taal.">
      <form id="push-form" class="space-y-4" @submit.prevent="sendPush.run()">
        <UiAlert v-if="sendPush.message.value" tone="danger">{{ sendPush.message.value }}</UiAlert>
        <TranslatedField v-model="pushForm.title" label="Titel" required :maxlength="65" :locales :default-locale="defaultLocale" :error="sendPush.field('title')" />
        <TranslatedField v-model="pushForm.body" label="Tekst" required multiline :rows="3" :maxlength="240" :locales :default-locale="defaultLocale" :error="sendPush.field('body')" />
      </form>
      <template #footer>
        <UiButton variant="secondary" @click="pushOpen = false">Annuleren</UiButton>
        <UiButton type="submit" form="push-form" :loading="sendPush.loading.value">Versturen</UiButton>
      </template>
    </UiModal>
  </div>
</template>
