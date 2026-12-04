<script setup lang="ts">
import { computed, onMounted, reactive, ref } from 'vue'
import { brandCssVariables, contrastRatio, errorMessage, Permission, type Branding, type Item } from '@eventos/web-core'
import { UiAlert, UiAvatar, UiButton, UiCard, UiColorInput, UiFileDrop, UiInput, UiPageHeader, UiSpinner, useAsync, useConfirm, useToast } from '@eventos/web-ui'
import { api } from '../../api'
import { can, currentOrganization, updateOrganization } from '../../organizations'

const props = defineProps<{ org: string }>()
const toast = useToast()
const { confirm } = useConfirm()
const branding = ref<Branding | null>(null)
const form = reactive({ display_name: '', primary_color: '#4F46E5', accent_color: '#0EA5E9' })
const editable = computed(() => can(Permission.OrganizationUpdate) && currentOrganization.value?.status !== 'suspended')
const uploading = ref(false)
const loadError = ref<string | null>(null)

function apply(next: Branding): void {
  branding.value = next
  Object.assign(form, { display_name: next.display_name ?? '', primary_color: next.primary_color, accent_color: next.accent_color })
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
  apply((await api.patch<Item<Branding>>(`/organizations/${props.org}/branding`, { ...form, display_name: form.display_name.trim() || null })).data)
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
      </div>

      <div class="min-w-0 lg:col-span-2">
        <div class="sticky top-24">
          <p class="mb-2 text-sm font-medium text-slate-500">Voorbeeld</p>
          <div :style="preview" class="overflow-hidden rounded-2xl border border-slate-200 bg-white shadow-sm">
            <div class="flex items-center gap-3 px-5 py-4" style="background: var(--brand-primary); color: var(--brand-primary-contrast)">
              <div class="flex size-10 items-center justify-center overflow-hidden rounded-xl bg-white/90 p-1">
                <img v-if="branding.logo_url" :src="branding.logo_url" alt="" class="max-h-full max-w-full object-contain" />
                <span v-else class="text-sm font-bold" style="color: var(--brand-primary)">{{ previewName.slice(0, 2).toUpperCase() }}</span>
              </div>
              <p class="font-semibold">{{ previewName }}</p>
            </div>
            <div class="space-y-4 p-5">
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
