<script setup lang="ts">
import { computed, inject, onMounted, reactive, ref } from 'vue'
import { contrastRatio, errorMessage, type Item } from '@eventos/web-core'
import { UiAlert, UiButton, UiCard, UiColorInput, UiFileDrop, UiInput, UiSpinner, UiSwitch, useAsync, useConfirm, useToast } from '@eventos/web-ui'
import { api } from '../../../../api'
import { eventContextKey } from '../eventContext'
import { localeLabels, supportedLocales, type ExperienceSettings, type Locale } from './experience'

const props = defineProps<{ org: string; event: string }>()
const context = inject(eventContextKey)!
const toast = useToast()
const { confirm } = useConfirm()
const base = computed(() => `/organizations/${props.org}/events/${props.event}/experience`)
const canManage = computed(() => context.event.value?.abilities?.manage_content ?? false)

const settings = ref<ExperienceSettings | null>(null)
const loadError = ref<string | null>(null)
const uploading = ref(false)
const form = reactive({
  locales: ['nl'] as Locale[],
  default_locale: 'nl' as Locale,
  ownColors: false,
  primary_color: '#4F46E5',
  accent_color: '#0EA5E9',
  contact: { email: '', phone: '', emergency_phone: '', website: '', address: '', hours: '', instagram: '', facebook: '', tiktok: '' },
})

function apply(next: ExperienceSettings): void {
  settings.value = next
  form.locales = [...next.locales]
  form.default_locale = next.default_locale
  form.ownColors = next.event_branding.primary_color !== null
  form.primary_color = next.branding.primary_color
  form.accent_color = next.branding.accent_color
  const c = next.contact
  form.contact = {
    email: c.email ?? '', phone: c.phone ?? '', emergency_phone: c.emergency_phone ?? '', website: c.website ?? '', address: c.address ?? '', hours: c.hours ?? '',
    instagram: c.socials.instagram ?? '', facebook: c.socials.facebook ?? '', tiktok: c.socials.tiktok ?? '',
  }
}

onMounted(async () => {
  try {
    apply((await api.get<Item<ExperienceSettings>>(base.value)).data)
  } catch (e) {
    loadError.value = errorMessage(e)
  }
})

function toggleLocale(locale: Locale, on: boolean): void {
  form.locales = on ? supportedLocales.filter((l) => l === locale || form.locales.includes(l)) : form.locales.filter((l) => l !== locale)
  const first = form.locales[0]
  if (!form.locales.includes(form.default_locale) && first) form.default_locale = first
}

const save = useAsync(async () => {
  const c = form.contact
  apply((await api.patch<Item<ExperienceSettings>>(base.value, {
    locales: form.locales,
    default_locale: form.default_locale,
    primary_color: form.ownColors ? form.primary_color : null,
    accent_color: form.ownColors ? form.accent_color : null,
    contact: {
      email: c.email || null, phone: c.phone || null, emergency_phone: c.emergency_phone || null, website: c.website || null,
      address: c.address || null, hours: c.hours || null,
      socials: { instagram: c.instagram || null, facebook: c.facebook || null, tiktok: c.tiktok || null },
    },
  })).data)
  toast.success('App-instellingen opgeslagen. De bezoekersapp haalt ze op bij de volgende synchronisatie.')
})

async function upload(file: File): Promise<void> {
  uploading.value = true
  const body = new FormData()
  body.append('logo', file)
  try {
    apply((await api.post<Item<ExperienceSettings>>(`${base.value}/logo`, body)).data)
    toast.success('Logo geüpload.')
  } catch (e) {
    toast.error(errorMessage(e))
  } finally {
    uploading.value = false
  }
}

async function removeLogo(): Promise<void> {
  const { confirmed } = await confirm({ title: 'Eventlogo verwijderen?', message: 'De app toont opnieuw het logo van je organisatie.', confirmLabel: 'Verwijderen', tone: 'danger' })
  if (!confirmed) return
  try {
    apply((await api.delete<Item<ExperienceSettings>>(`${base.value}/logo`)).data)
    toast.success('Logo verwijderd.')
  } catch (e) {
    toast.error(errorMessage(e))
  }
}

const lowContrast = computed(() => form.ownColors && contrastRatio(form.primary_color, '#FFFFFF') < 4.5)
</script>

<template>
  <UiAlert v-if="loadError" tone="danger">{{ loadError }}</UiAlert>
  <div v-else-if="!settings" class="flex justify-center py-20 text-slate-400"><UiSpinner :size="28" /></div>
  <form v-else class="grid gap-6 lg:grid-cols-3" @submit.prevent="save.run()">
    <div class="space-y-6 lg:col-span-2">
      <UiAlert v-if="save.message.value" tone="danger">{{ save.message.value }}</UiAlert>
      <UiAlert v-if="!canManage" tone="info">Je kan deze instellingen bekijken, maar niet wijzigen.</UiAlert>

      <UiCard title="Talen" description="In welke talen toon je de inhoud in de bezoekersapp? De app kiest de taal van het toestel en valt terug op de standaardtaal.">
        <fieldset :disabled="!canManage" class="space-y-4">
          <legend class="sr-only">Ingeschakelde talen</legend>
          <UiSwitch v-for="l in supportedLocales" :key="l" :model-value="form.locales.includes(l)" :label="localeLabels[l]" :disabled="!canManage || (form.locales.length === 1 && form.locales.includes(l))" @update:model-value="toggleLocale(l, $event)" />
          <div>
            <label for="default-locale" class="block text-sm font-medium text-slate-700">Standaardtaal</label>
            <select id="default-locale" v-model="form.default_locale" class="mt-1.5 block w-full rounded-lg border border-slate-300 px-3 py-2 text-sm sm:w-64">
              <option v-for="l in form.locales" :key="l" :value="l">{{ localeLabels[l] }}</option>
            </select>
            <p v-if="save.field('default_locale')" class="mt-1 text-sm text-red-600" role="alert">{{ save.field('default_locale') }}</p>
            <p class="mt-1 text-xs text-slate-500">Teksten in de standaardtaal zijn verplicht; andere vertalingen zijn optioneel.</p>
          </div>
        </fieldset>
      </UiCard>

      <UiCard title="Branding van dit evenement" description="Standaard gebruikt de app de kleuren en het logo van je organisatie.">
        <fieldset :disabled="!canManage" class="space-y-4">
          <UiSwitch v-model="form.ownColors" label="Eigen kleuren voor dit evenement" description="Bijvoorbeeld de huisstijl van deze editie." />
          <div v-if="form.ownColors" class="grid gap-4 sm:grid-cols-2">
            <UiColorInput v-model="form.primary_color" label="Hoofdkleur" :error="save.field('primary_color')" />
            <UiColorInput v-model="form.accent_color" label="Accentkleur" :error="save.field('accent_color')" />
          </div>
          <UiAlert v-if="lowContrast" tone="warning">Witte tekst op deze hoofdkleur is moeilijk leesbaar (contrast onder 4,5:1). Kies een donkerdere kleur voor een toegankelijke app.</UiAlert>
          <div class="flex flex-wrap items-center gap-4">
            <img v-if="settings.event_branding.logo_url" :src="settings.event_branding.logo_url" alt="Huidig eventlogo" class="size-16 rounded-lg border border-slate-200 object-contain" />
            <div class="min-w-64 flex-1">
              <UiFileDrop :accept="['image/png', 'image/jpeg', 'image/webp']" :max-bytes="4 * 1024 * 1024" label="Eventlogo (PNG, JPG of WebP, max 4 MB)" :disabled="!canManage || uploading" @select="upload" @reject="toast.error($event)" />
            </div>
            <UiButton v-if="settings.event_branding.logo_url && canManage" variant="ghost" icon="trash" @click="removeLogo">Logo verwijderen</UiButton>
          </div>
        </fieldset>
      </UiCard>

      <UiCard title="Contact" description="Getoond op het contactscherm van de app. Een noodnummer verschijnt prominent.">
        <fieldset :disabled="!canManage" class="grid gap-4 sm:grid-cols-2">
          <UiInput v-model="form.contact.email" type="email" label="E-mail" autocomplete="off" :error="save.field('contact.email')" />
          <UiInput v-model="form.contact.phone" type="tel" label="Telefoon" :error="save.field('contact.phone')" />
          <UiInput v-model="form.contact.emergency_phone" type="tel" label="Noodnummer op het terrein" :error="save.field('contact.emergency_phone')" />
          <UiInput v-model="form.contact.website" type="url" label="Website" :error="save.field('contact.website')" />
          <UiInput v-model="form.contact.address" label="Adres infopunt" class="sm:col-span-2" />
          <UiInput v-model="form.contact.hours" label="Openingsuren infopunt" class="sm:col-span-2" />
          <UiInput v-model="form.contact.instagram" type="url" label="Instagram" :error="save.field('contact.socials.instagram')" />
          <UiInput v-model="form.contact.facebook" type="url" label="Facebook" :error="save.field('contact.socials.facebook')" />
          <UiInput v-model="form.contact.tiktok" type="url" label="TikTok" :error="save.field('contact.socials.tiktok')" />
        </fieldset>
      </UiCard>

      <div v-if="canManage" class="flex justify-end"><UiButton type="submit" :loading="save.loading.value">Opslaan</UiButton></div>
    </div>

    <aside class="space-y-4" aria-label="Voorbeeld">
      <UiCard title="Voorbeeld in de app">
        <div class="overflow-hidden rounded-2xl border border-slate-200">
          <div class="flex items-center gap-3 px-4 py-3 text-white" :style="{ background: form.ownColors ? form.primary_color : settings.branding.primary_color }">
            <img v-if="settings.branding.logo_url" :src="settings.branding.logo_url" alt="" class="size-8 rounded bg-white/90 object-contain p-0.5" />
            <span class="font-semibold">{{ context.event.value?.name }}</span>
          </div>
          <div class="space-y-2 p-4 text-sm">
            <p class="font-medium text-slate-900">Vandaag op het programma</p>
            <span class="inline-block rounded-full px-3 py-1 text-xs font-semibold text-white" :style="{ background: form.ownColors ? form.accent_color : settings.branding.accent_color }">Favoriet</span>
          </div>
        </div>
        <p class="mt-3 text-xs text-slate-500">Inhoudsversie {{ settings.content_version }}<template v-if="settings.content_updated_at"> · laatst gewijzigd {{ new Date(settings.content_updated_at).toLocaleString('nl-BE') }}</template></p>
      </UiCard>
    </aside>
  </form>
</template>
