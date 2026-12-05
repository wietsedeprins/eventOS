<script setup lang="ts">
import { computed, onMounted, reactive, ref } from 'vue'
import { brandCssVariables, contrastRatio, errorMessage, FONTS, fontCss, ModuleKey, Permission, type Branding, type Item, type Translations } from '@eventos/web-core'
import { UiAlert, UiAvatar, UiButton, UiCard, UiColorInput, UiFileDrop, UiInput, UiPageHeader, UiSelect, UiSpinner, UiTextarea, useAsync, useConfirm, useToast } from '@eventos/web-ui'
import { api } from '../../api'
import { loadFont } from '../../fonts'
import { can, currentOrganization, hasModule, updateOrganization } from '../../organizations'

const props = defineProps<{ org: string }>()
const toast = useToast()
const { confirm } = useConfirm()
const branding = ref<Branding | null>(null)
const form = reactive({
  display_name: '', primary_color: '#4F46E5', accent_color: '#0EA5E9',
  font_family: 'system', heading_font_family: '',
  welcome_title: {} as Translations, welcome_text: {} as Translations,
  email_sender_name: '', email_reply_to: '', email_footer: '',
})
const locales = [{ key: 'nl', label: 'Nederlands' }, { key: 'en', label: 'Engels' }, { key: 'fr', label: 'Frans' }, { key: 'de', label: 'Duits' }] as const
const whiteLabel = computed(() => hasModule(ModuleKey.WhiteLabel))
const fontOptions = FONTS.map((f) => ({ value: f.key, label: f.name }))
const headingOptions = [{ value: '', label: 'Zelfde als tekst' }, ...fontOptions]
const editable = computed(() => can(Permission.OrganizationUpdate) && currentOrganization.value?.status !== 'suspended')
const uploading = ref(false)
const loadError = ref<string | null>(null)

function apply(next: Branding): void {
  branding.value = next
  Object.assign(form, {
    display_name: next.display_name ?? '', primary_color: next.primary_color, accent_color: next.accent_color,
    font_family: next.typography?.font_family ?? 'system',
    heading_font_family: next.typography && next.typography.heading_font_family !== next.typography.font_family ? next.typography.heading_font_family : '',
    welcome_title: { ...(next.welcome?.title ?? {}) }, welcome_text: { ...(next.welcome?.text ?? {}) },
    email_sender_name: next.email?.sender_name ?? '', email_reply_to: next.email?.reply_to ?? '', email_footer: next.email?.footer ?? '',
  })
  if (currentOrganization.value) updateOrganization({ ...currentOrganization.value, branding: next })
}

onMounted(async () => {
  try {
    apply((await api.get<Item<Branding>>(`/organizations/${props.org}/branding`)).data)
  } catch (e) {
    loadError.value = errorMessage(e)
  }
})

const save = useAsync(async () => {
  const base = { display_name: form.display_name.trim() || null, primary_color: form.primary_color, accent_color: form.accent_color }
  // White-label fields only with the module: the API refuses changes to them otherwise.
  const extra = whiteLabel.value ? {
    font_family: form.font_family, heading_font_family: form.heading_font_family || null,
    welcome_title: form.welcome_title, welcome_text: form.welcome_text,
    email_sender_name: form.email_sender_name.trim() || null, email_reply_to: form.email_reply_to.trim() || null, email_footer: form.email_footer.trim() || null,
  } : {}
  apply((await api.patch<Item<Branding>>(`/organizations/${props.org}/branding`, { ...base, ...extra })).data)
  toast.success('Branding opgeslagen.')
})

async function upload(file: File): Promise<void> {
  uploading.value = true
  const body = new FormData()
  body.append('logo', file)
  try {
    apply((await api.post<Item<Branding>>(`/organizations/${props.org}/branding/logo`, body)).data)
    toast.success('Logo geüpload.')
  } catch (e) {
    toast.error(errorMessage(e))
  } finally {
    uploading.value = false
  }
}

async function removeLogo(): Promise<void> {
  const { confirmed } = await confirm({ title: 'Logo verwijderen?', message: 'De initialen van je organisatie worden opnieuw getoond.', confirmLabel: 'Verwijderen', tone: 'danger' })
  if (!confirmed) return
  try {
    apply((await api.delete<Item<Branding>>(`/organizations/${props.org}/branding/logo`)).data)
    toast.success('Logo verwijderd.')
  } catch (e) {
    toast.error(errorMessage(e))
  }
}

async function uploadImage(kind: 'app-icon' | 'welcome-image', file: File): Promise<void> {
  uploading.value = true
  const body = new FormData()
  body.append('image', file)
  try {
    apply((await api.post<Item<Branding>>(`/organizations/${props.org}/branding/${kind}`, body)).data)
    toast.success(kind === 'app-icon' ? 'App-icoon geüpload.' : 'Welkomstbeeld geüpload.')
  } catch (e) {
    toast.error(errorMessage(e))
  } finally {
    uploading.value = false
  }
}

async function removeImage(kind: 'app-icon' | 'welcome-image'): Promise<void> {
  try {
    apply((await api.delete<Item<Branding>>(`/organizations/${props.org}/branding/${kind}`)).data)
    toast.success('Afbeelding verwijderd.')
  } catch (e) {
    toast.error(errorMessage(e))
  }
}

const fonts = computed(() => {
  loadFont(form.font_family)
  loadFont(form.heading_font_family || form.font_family)
  return { body: fontCss(form.font_family), heading: fontCss(form.heading_font_family || form.font_family) }
})

const preview = computed(() => brandCssVariables({ primary: form.primary_color, accent: form.accent_color }))
const lowContrast = computed(() => contrastRatio(form.primary_color, '#FFFFFF') < 3 && contrastRatio(form.primary_color, '#111827') < 3)
const previewName = computed(() => form.display_name.trim() || currentOrganization.value?.name || '')
</script>

<template>
  <div>
    <UiPageHeader title="Branding" description="Je logo en kleuren in het portaal en later in de bezoekersapp, op bonnen en e-mails." />
    <UiAlert v-if="loadError" tone="danger">{{ loadError }}</UiAlert>
    <div v-else-if="!branding" class="flex justify-center py-20 text-slate-400"><UiSpinner :size="28" /></div>

    <div v-else class="grid gap-6 lg:grid-cols-5">
      <div class="min-w-0 space-y-6 lg:col-span-3">
        <UiAlert v-if="!can(Permission.OrganizationUpdate)" tone="info">Enkel organisatiebeheerders kunnen de branding wijzigen.</UiAlert>

        <UiCard title="Logo" description="PNG, JPG of WebP, max. 2 MB. We schalen het logo naar maximaal 512 pixels.">
          <div class="flex flex-col gap-5 sm:flex-row sm:items-center">
            <div class="flex size-28 shrink-0 items-center justify-center rounded-2xl border border-slate-200 bg-slate-50 p-3">
              <img v-if="branding.logo_url" :src="branding.logo_url" alt="Huidig logo" class="max-h-full max-w-full object-contain" />
              <UiAvatar v-else :name="previewName" size="lg" square />
            </div>
            <div v-if="editable" class="flex-1 space-y-3">
              <div class="relative">
                <UiFileDrop
                  :accept="['image/png', 'image/jpeg', 'image/webp']"
                  :max-bytes="2 * 1024 * 1024"
                  :disabled="uploading"
                  label="Sleep je logo hierheen of klik om te kiezen"
                  hint="Een vierkant logo met transparante achtergrond werkt het best."
                  @select="upload"
                  @reject="toast.error"
                />
                <div v-if="uploading" class="absolute inset-0 flex items-center justify-center rounded-xl bg-white/70 text-brand"><UiSpinner :size="24" /></div>
              </div>
              <UiButton v-if="branding.logo_url" variant="ghost" size="sm" icon="trash" @click="removeLogo">Logo verwijderen</UiButton>
            </div>
          </div>
        </UiCard>

        <UiCard title="Naam en kleuren">
          <form id="branding" class="space-y-5" novalidate @submit.prevent="save.run()">
            <UiAlert v-if="save.message.value" tone="danger">{{ save.message.value }}</UiAlert>
            <fieldset :disabled="!editable" class="space-y-5">
              <UiInput v-model="form.display_name" label="Weergavenaam" :placeholder="currentOrganization?.name" hint="Optioneel: de naam die bezoekers zien, bv. de naam van je festival." maxlength="120" :error="save.field('display_name')" />
              <div class="grid gap-5 sm:grid-cols-2">
                <UiColorInput v-model="form.primary_color" label="Primaire kleur" hint="Knoppen, actieve menu-items, accenten." :error="save.field('primary_color')" />
                <UiColorInput v-model="form.accent_color" label="Accentkleur" hint="Secundaire accenten en grafieken." :error="save.field('accent_color')" />
              </div>
              <UiAlert v-if="lowContrast" tone="warning">Deze primaire kleur heeft weinig contrast met tekst. Kies een donkerdere of lichtere tint voor de leesbaarheid.</UiAlert>
            </fieldset>
          </form>
          <template v-if="editable" #footer>
            <UiButton type="submit" form="branding" :loading="save.loading.value">Branding opslaan</UiButton>
          </template>
        </UiCard>

        <UiAlert v-if="!whiteLabel" tone="info" title="White-label">
          Lettertypes, een eigen welkomstscherm, een app-icoon, e-mailbranding en eigen domeinnamen horen bij de module White-label.
          <RouterLink v-if="can(Permission.SubscriptionView)" :to="{ name: 'subscription', params: { org } }" class="font-medium underline">Bekijk je abonnement</RouterLink>
        </UiAlert>

        <template v-else>
          <UiCard title="Typografie" description="Lettertypes uit een vaste lijst; we hosten ze zelf, bezoekers laden niets van derden.">
            <fieldset :disabled="!editable" class="grid gap-5 sm:grid-cols-2">
              <UiSelect v-model="form.font_family" form="branding" label="Lettertype" :options="fontOptions" :error="save.field('font_family')" />
              <UiSelect v-model="form.heading_font_family" form="branding" label="Lettertype titels" :options="headingOptions" :error="save.field('heading_font_family')" />
            </fieldset>
            <p class="mt-4 text-2xl font-bold" :style="{ fontFamily: fonts.heading }">Welkom op het festival</p>
            <p class="text-sm text-slate-600" :style="{ fontFamily: fonts.body }">Bekijk het programma, waardeer je wallet op en betaal cashless.</p>
          </UiCard>

          <UiCard title="Welkomstscherm" description="Het eerste scherm van de bezoekersapp. Per evenement kan je dit nog overschrijven.">
            <fieldset :disabled="!editable" class="space-y-4">
              <div v-for="l in locales" :key="l.key" class="grid gap-3 sm:grid-cols-2">
                <UiInput v-model="form.welcome_title[l.key]" form="branding" :label="`Titel · ${l.label}`" maxlength="80" :error="save.field(`welcome_title.${l.key}`)" />
                <UiTextarea v-model="form.welcome_text[l.key]" form="branding" :label="`Tekst · ${l.label}`" maxlength="500" :rows="2" :error="save.field(`welcome_text.${l.key}`)" />
              </div>
              <div class="flex flex-wrap items-center gap-4">
                <img v-if="branding.welcome?.image_url" :src="branding.welcome.image_url" alt="Huidig welkomstbeeld" class="h-20 rounded-lg border border-slate-200 object-cover" />
                <div v-if="editable" class="min-w-64 flex-1">
                  <UiFileDrop :accept="['image/png', 'image/jpeg', 'image/webp']" :max-bytes="4 * 1024 * 1024" :disabled="uploading" label="Welkomstbeeld (liggend, max 4 MB)" @select="uploadImage('welcome-image', $event)" @reject="toast.error" />
                </div>
                <UiButton v-if="editable && branding.welcome?.image_url" variant="ghost" size="sm" icon="trash" @click="removeImage('welcome-image')">Verwijderen</UiButton>
              </div>
            </fieldset>
          </UiCard>

          <UiCard title="App-icoon" description="Vierkant, minstens 1024 × 1024 pixels. Gebruikt voor je eigen app en als icoon op het startscherm. Transparantie wordt wit.">
            <div class="flex flex-col gap-5 sm:flex-row sm:items-center">
              <div class="flex size-24 shrink-0 items-center justify-center overflow-hidden rounded-[22%] border border-slate-200 bg-slate-50">
                <img v-if="branding.app_icon_url" :src="branding.app_icon_url" alt="Huidig app-icoon" class="size-full object-cover" />
                <span v-else class="text-xs text-slate-400">Geen icoon</span>
              </div>
              <div v-if="editable" class="flex-1 space-y-3">
                <UiFileDrop :accept="['image/png', 'image/jpeg', 'image/webp']" :max-bytes="4 * 1024 * 1024" :disabled="uploading" label="Sleep je app-icoon hierheen" @select="uploadImage('app-icon', $event)" @reject="toast.error" />
                <UiButton v-if="branding.app_icon_url" variant="ghost" size="sm" icon="trash" @click="removeImage('app-icon')">App-icoon verwijderen</UiButton>
              </div>
            </div>
          </UiCard>

          <UiCard v-if="branding.email" title="E-mails" description="Uitnodigingen en andere e-mails tonen je naam, logo en kleur. We versturen altijd vanaf het adres van het platform, zodat ze niet in spam belanden.">
            <fieldset :disabled="!editable" class="space-y-4">
              <div class="grid gap-4 sm:grid-cols-2">
                <UiInput v-model="form.email_sender_name" form="branding" label="Afzendernaam" maxlength="80" :placeholder="previewName" :error="save.field('email_sender_name')" />
                <UiInput v-model="form.email_reply_to" form="branding" type="email" label="Antwoordadres" placeholder="info@jouwfestival.be" :error="save.field('email_reply_to')" />
              </div>
              <UiTextarea v-model="form.email_footer" form="branding" label="Voettekst" maxlength="500" :rows="3" hint="Bijvoorbeeld je juridische naam en adres." :error="save.field('email_footer')" />
            </fieldset>
          </UiCard>

          <div v-if="editable" class="flex justify-end">
            <UiButton type="submit" form="branding" :loading="save.loading.value">Branding opslaan</UiButton>
          </div>
        </template>
      </div>

      <div class="min-w-0 lg:col-span-2">
        <div class="sticky top-24">
          <p class="mb-2 text-sm font-medium text-slate-500">Voorbeeld</p>
          <div :style="[preview, { fontFamily: fonts.body }]" class="overflow-hidden rounded-2xl border border-slate-200 bg-white shadow-sm">
            <div class="flex items-center gap-3 px-5 py-4" style="background: var(--brand-primary); color: var(--brand-primary-contrast)">
              <div class="flex size-10 items-center justify-center overflow-hidden rounded-xl bg-white/90 p-1">
                <img v-if="branding.logo_url" :src="branding.logo_url" alt="" class="max-h-full max-w-full object-contain" />
                <span v-else class="text-sm font-bold" style="color: var(--brand-primary)">{{ previewName.slice(0, 2).toUpperCase() }}</span>
              </div>
              <p class="font-semibold" :style="{ fontFamily: fonts.heading }">{{ previewName }}</p>
            </div>
            <div class="space-y-4 p-5">
              <p v-if="whiteLabel && form.welcome_title.nl" class="text-xl font-bold" :style="{ fontFamily: fonts.heading }">{{ form.welcome_title.nl }}</p>
              <div>
                <p class="text-sm text-slate-500">Saldo</p>
                <p class="text-3xl font-bold tracking-tight">€ 24,50</p>
              </div>
              <div class="h-2 overflow-hidden rounded-full bg-slate-100">
                <div class="h-full w-2/3 rounded-full" style="background: var(--brand-accent)" />
              </div>
              <button type="button" class="w-full rounded-xl py-2.5 text-sm font-semibold" style="background: var(--brand-primary); color: var(--brand-primary-contrast)" tabindex="-1">
                Opwaarderen
              </button>
              <span class="inline-flex rounded-full px-2.5 py-1 text-xs font-medium" style="background: var(--brand-accent); color: var(--brand-accent-contrast)">Zomerdeal</span>
            </div>
          </div>
          <p class="mt-2 text-xs text-slate-500">Een indruk van hoe bezoekers je branding later zien in de app.</p>
        </div>
      </div>
    </div>
  </div>
</template>
