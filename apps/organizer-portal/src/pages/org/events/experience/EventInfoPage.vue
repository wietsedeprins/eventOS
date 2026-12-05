<script setup lang="ts">
import { computed, inject, onMounted, ref } from 'vue'
import { errorMessage, type Item } from '@eventos/web-core'
import { UiAlert, UiBadge, UiButton, UiCard, UiEmptyState, UiModal, UiSelect, UiSpinner, UiSwitch, useAsync, useConfirm, useToast } from '@eventos/web-ui'
import { api } from '../../../../api'
import { eventContextKey } from '../eventContext'
import TranslatedField from './TranslatedField.vue'
import { useLocales } from './useLocales'
import { cleanTranslated, infoCategoryLabels, missingLocales, pick, type FaqItem, type InfoPage, type Translated } from './experience'

const props = defineProps<{ org: string; event: string }>()
const context = inject(eventContextKey)!
const toast = useToast()
const { confirm } = useConfirm()
const base = computed(() => `/organizations/${props.org}/events/${props.event}`)
const canManage = computed(() => context.event.value?.abilities?.manage_content ?? false)
const { locales, defaultLocale, load: loadLocales } = useLocales()

interface InfoData { categories: string[]; info: InfoPage[]; faq: FaqItem[] }
const data = ref<InfoData | null>(null)
const loadError = ref<string | null>(null)

async function load(): Promise<void> {
  try {
    await loadLocales(props.org, props.event)
    data.value = (await api.get<Item<InfoData>>(`${base.value}/info`)).data
  } catch (e) {
    loadError.value = errorMessage(e)
  }
}
onMounted(load)

async function remove(path: string, label: string): Promise<void> {
  const { confirmed } = await confirm({ title: `${label} verwijderen?`, message: 'Dit verdwijnt uit de bezoekersapp bij de volgende synchronisatie.', confirmLabel: 'Verwijderen', tone: 'danger' })
  if (!confirmed) return
  try {
    await api.delete(`${base.value}/${path}`)
    toast.success('Verwijderd.')
    await load()
  } catch (e) {
    toast.error(errorMessage(e))
  }
}

async function move(type: 'faq' | 'info', index: number, delta: -1 | 1): Promise<void> {
  if (!data.value) return
  const ids = (type === 'faq' ? data.value.faq : data.value.info).map((i) => i.id)
  const target = index + delta
  const a = ids[index]
  const b = ids[target]
  if (a === undefined || b === undefined) return
  ids[index] = b
  ids[target] = a
  try {
    data.value = (await api.post<Item<InfoData>>(`${base.value}/info/reorder`, { type, order: ids })).data
  } catch (e) {
    toast.error(errorMessage(e))
  }
}

const gaps = (values: (Translated | null)[]) => [...new Set(values.flatMap((v) => missingLocales(v, locales.value)))]

// --- Info page form -----------------------------------------------------------------
const infoOpen = ref(false)
const infoEditing = ref<InfoPage | null>(null)
const infoForm = ref({ category: 'getting_there', title: {} as Translated, body: {} as Translated, published: true })
function openInfo(page: InfoPage | null = null): void {
  infoEditing.value = page
  infoForm.value = { category: page?.category ?? 'getting_there', title: { ...(page?.title ?? {}) }, body: { ...(page?.body ?? {}) }, published: page?.published ?? true }
  infoOpen.value = true
}
const saveInfo = useAsync(async () => {
  const f = infoForm.value
  const body = { category: f.category, title: cleanTranslated(f.title, locales.value), body: cleanTranslated(f.body, locales.value), published: f.published }
  if (infoEditing.value) await api.patch(`${base.value}/info-pages/${infoEditing.value.id}`, body)
  else await api.post(`${base.value}/info-pages`, body)
  infoOpen.value = false
  toast.success('Infopagina opgeslagen.')
  await load()
})

// --- FAQ form -----------------------------------------------------------------------
const faqOpen = ref(false)
const faqEditing = ref<FaqItem | null>(null)
const faqForm = ref({ category: {} as Translated, question: {} as Translated, answer: {} as Translated, published: true })
function openFaq(item: FaqItem | null = null): void {
  faqEditing.value = item
  faqForm.value = { category: { ...(item?.category ?? {}) }, question: { ...(item?.question ?? {}) }, answer: { ...(item?.answer ?? {}) }, published: item?.published ?? true }
  faqOpen.value = true
}
const saveFaq = useAsync(async () => {
  const f = faqForm.value
  const body = { category: cleanTranslated(f.category, locales.value), question: cleanTranslated(f.question, locales.value), answer: cleanTranslated(f.answer, locales.value), published: f.published }
  if (faqEditing.value) await api.patch(`${base.value}/faq/${faqEditing.value.id}`, body)
  else await api.post(`${base.value}/faq`, body)
  faqOpen.value = false
  toast.success('Vraag opgeslagen.')
  await load()
})

const categoryOptions = computed(() => (data.value?.categories ?? Object.keys(infoCategoryLabels)).map((c) => ({ value: c, label: infoCategoryLabels[c] ?? c })))
</script>

<template>
  <UiAlert v-if="loadError" tone="danger">{{ loadError }}</UiAlert>
  <div v-else-if="!data" class="flex justify-center py-20 text-slate-400"><UiSpinner :size="28" /></div>
  <div v-else class="grid gap-6 lg:grid-cols-2">
    <UiCard title="Praktische info" description="Bereikbaarheid, openingsuren, toegankelijkheid … Ook offline beschikbaar in de app." :padded="false">
      <template v-if="canManage" #actions><UiButton size="sm" icon="plus" @click="openInfo()">Pagina</UiButton></template>
      <UiEmptyState v-if="!data.info.length" title="Nog geen infopagina's" icon="info" />
      <ol v-else class="divide-y divide-slate-100">
        <li v-for="(page, i) in data.info" :key="page.id" class="flex items-center gap-3 px-5 py-3">
          <div class="min-w-0 flex-1">
            <p class="truncate font-medium text-slate-900">{{ pick(page.title, defaultLocale) }}</p>
            <p class="text-xs text-slate-500">
              {{ infoCategoryLabels[page.category] ?? page.category }}
              <template v-if="gaps([page.title, page.body]).length"> · <span class="text-amber-700">vertaling ontbreekt: {{ gaps([page.title, page.body]).join(', ').toUpperCase() }}</span></template>
            </p>
          </div>
          <UiBadge v-if="!page.published" tone="warning">Concept</UiBadge>
          <template v-if="canManage">
            <UiButton size="sm" variant="ghost" :disabled="i === 0" :aria-label="`${pick(page.title, defaultLocale)} omhoog`" @click="move('info', i, -1)">↑</UiButton>
            <UiButton size="sm" variant="ghost" :disabled="i === data.info.length - 1" :aria-label="`${pick(page.title, defaultLocale)} omlaag`" @click="move('info', i, 1)">↓</UiButton>
            <UiButton size="sm" variant="ghost" icon="pencil" :aria-label="`${pick(page.title, defaultLocale)} bewerken`" @click="openInfo(page)" />
            <UiButton size="sm" variant="ghost" icon="trash" :aria-label="`${pick(page.title, defaultLocale)} verwijderen`" @click="remove(`info-pages/${page.id}`, 'Infopagina')" />
          </template>
        </li>
      </ol>
    </UiCard>

    <UiCard title="Veelgestelde vragen" :padded="false">
      <template v-if="canManage" #actions><UiButton size="sm" icon="plus" @click="openFaq()">Vraag</UiButton></template>
      <UiEmptyState v-if="!data.faq.length" title="Nog geen vragen" icon="info" />
      <ol v-else class="divide-y divide-slate-100">
        <li v-for="(item, i) in data.faq" :key="item.id" class="flex items-center gap-3 px-5 py-3">
          <div class="min-w-0 flex-1">
            <p class="font-medium text-slate-900">{{ pick(item.question, defaultLocale) }}</p>
            <p class="line-clamp-1 text-xs text-slate-500">{{ pick(item.answer, defaultLocale) }}</p>
          </div>
          <UiBadge v-if="!item.published" tone="warning">Concept</UiBadge>
          <template v-if="canManage">
            <UiButton size="sm" variant="ghost" :disabled="i === 0" :aria-label="`Vraag omhoog`" @click="move('faq', i, -1)">↑</UiButton>
            <UiButton size="sm" variant="ghost" :disabled="i === data.faq.length - 1" :aria-label="`Vraag omlaag`" @click="move('faq', i, 1)">↓</UiButton>
            <UiButton size="sm" variant="ghost" icon="pencil" aria-label="Vraag bewerken" @click="openFaq(item)" />
            <UiButton size="sm" variant="ghost" icon="trash" aria-label="Vraag verwijderen" @click="remove(`faq/${item.id}`, 'Vraag')" />
          </template>
        </li>
      </ol>
    </UiCard>

    <UiModal v-model:open="infoOpen" :title="infoEditing ? 'Infopagina bewerken' : 'Nieuwe infopagina'" size="lg">
      <form id="info-form" class="space-y-4" @submit.prevent="saveInfo.run()">
        <UiAlert v-if="saveInfo.message.value" tone="danger">{{ saveInfo.message.value }}</UiAlert>
        <UiSelect v-model="infoForm.category" label="Categorie" :options="categoryOptions" />
        <TranslatedField v-model="infoForm.title" label="Titel" required :maxlength="120" :locales :default-locale="defaultLocale" :error="saveInfo.field('title')" />
        <TranslatedField v-model="infoForm.body" label="Tekst" required multiline :rows="8" :maxlength="10000" :locales :default-locale="defaultLocale" :error="saveInfo.field('body')" hint="Gewone tekst; een lege regel begint een nieuwe alinea." />
        <UiSwitch v-model="infoForm.published" label="Gepubliceerd" />
      </form>
      <template #footer>
        <UiButton variant="secondary" @click="infoOpen = false">Annuleren</UiButton>
        <UiButton type="submit" form="info-form" :loading="saveInfo.loading.value">Opslaan</UiButton>
      </template>
    </UiModal>

    <UiModal v-model:open="faqOpen" :title="faqEditing ? 'Vraag bewerken' : 'Nieuwe vraag'" size="lg">
      <form id="faq-form" class="space-y-4" @submit.prevent="saveFaq.run()">
        <UiAlert v-if="saveFaq.message.value" tone="danger">{{ saveFaq.message.value }}</UiAlert>
        <TranslatedField v-model="faqForm.category" label="Rubriek (optioneel)" :maxlength="60" :locales :default-locale="defaultLocale" hint="Bijvoorbeeld: Betalen, Tickets" />
        <TranslatedField v-model="faqForm.question" label="Vraag" required :maxlength="300" :locales :default-locale="defaultLocale" :error="saveFaq.field('question')" />
        <TranslatedField v-model="faqForm.answer" label="Antwoord" required multiline :rows="5" :maxlength="4000" :locales :default-locale="defaultLocale" :error="saveFaq.field('answer')" />
        <UiSwitch v-model="faqForm.published" label="Gepubliceerd" />
      </form>
      <template #footer>
        <UiButton variant="secondary" @click="faqOpen = false">Annuleren</UiButton>
        <UiButton type="submit" form="faq-form" :loading="saveFaq.loading.value">Opslaan</UiButton>
      </template>
    </UiModal>
  </div>
</template>
