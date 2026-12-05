<script setup lang="ts">
import { computed, onMounted, reactive, ref } from 'vue'
import { domainPurposeLabels, domainStatusLabels, errorMessage, formatDateTime, ModuleKey, Permission, type CustomDomain, type Item } from '@eventos/web-core'
import { UiAlert, UiButton, UiCard, UiEmptyState, UiInput, UiModal, UiPageHeader, UiSelect, UiSpinner, UiStatusBadge, useAsync, useConfirm, useToast } from '@eventos/web-ui'
import { api } from '../../api'
import { can, hasModule } from '../../organizations'

const props = defineProps<{ org: string }>()
const toast = useToast()
const { confirm } = useConfirm()
const domains = ref<CustomDomain[] | null>(null)
const error = ref<string | null>(null)
const adding = ref(false)
const verifying = ref<string | null>(null)
const form = reactive({ hostname: '', purpose: 'portal' })
const editable = computed(() => can(Permission.OrganizationUpdate) && hasModule(ModuleKey.WhiteLabel))
const purposeOptions = Object.entries(domainPurposeLabels).map(([value, label]) => ({ value, label }))

async function load(): Promise<void> {
  try {
    domains.value = (await api.get<{ data: CustomDomain[] }>(`/organizations/${props.org}/domains`)).data
  } catch (e) {
    error.value = errorMessage(e)
  }
}
onMounted(load)

const add = useAsync(async () => {
  const created = (await api.post<Item<CustomDomain>>(`/organizations/${props.org}/domains`, form)).data
  domains.value = [...(domains.value ?? []), created].sort((a, b) => a.hostname.localeCompare(b.hostname))
  adding.value = false
  form.hostname = ''
  toast.success('Domeinnaam toegevoegd. Maak nu het DNS-record aan.')
})

async function verify(domain: CustomDomain): Promise<void> {
  verifying.value = domain.id
  try {
    const next = (await api.post<Item<CustomDomain>>(`/organizations/${props.org}/domains/${domain.id}/verify`)).data
    domains.value = domains.value?.map((d) => (d.id === next.id ? next : d)) ?? null
    if (next.status === 'verified') toast.success(`${next.hostname} is geverifieerd.`)
    else toast.error(next.last_error ?? 'Verificatie mislukt.')
  } catch (e) {
    toast.error(errorMessage(e))
  } finally {
    verifying.value = null
  }
}

async function remove(domain: CustomDomain): Promise<void> {
  const { confirmed } = await confirm({ title: `${domain.hostname} verwijderen?`, message: 'De domeinnaam werkt daarna niet meer voor je organisatie.', confirmLabel: 'Verwijderen', tone: 'danger' })
  if (!confirmed) return
  try {
    await api.delete(`/organizations/${props.org}/domains/${domain.id}`)
    domains.value = domains.value?.filter((d) => d.id !== domain.id) ?? null
    toast.success('Domeinnaam verwijderd.')
  } catch (e) {
    toast.error(errorMessage(e))
  }
}

async function copy(text: string): Promise<void> {
  await navigator.clipboard?.writeText(text)
  toast.success('Gekopieerd.')
}
</script>

<template>
  <div>
    <UiPageHeader title="Domeinnamen" description="Open het portaal of de bezoekerswebsite op je eigen domein, bv. portaal.jouwfestival.be. Je bewijst met een DNS-record dat het domein van jou is.">
      <template #actions>
        <UiButton v-if="editable" icon="plus" @click="adding = true">Domeinnaam toevoegen</UiButton>
      </template>
    </UiPageHeader>

    <UiAlert v-if="!hasModule(ModuleKey.WhiteLabel)" tone="info" class="mb-6">Eigen domeinnamen horen bij de module White-label.</UiAlert>
    <UiAlert v-if="error" tone="danger">{{ error }}</UiAlert>
    <div v-else-if="!domains" class="flex justify-center py-20 text-slate-400"><UiSpinner :size="28" /></div>
    <UiEmptyState v-else-if="domains.length === 0" icon="globe" title="Nog geen domeinnamen" description="Voeg een domeinnaam toe om je portaal of bezoekerswebsite onder je eigen naam te tonen." />

    <div v-else class="space-y-4">
      <UiCard v-for="d in domains" :key="d.id">
        <div class="flex flex-wrap items-start justify-between gap-4">
          <div>
            <p class="font-mono text-base font-semibold">{{ d.hostname }}</p>
            <p class="text-sm text-slate-500">{{ domainPurposeLabels[d.purpose] }}<template v-if="d.verified_at"> · geverifieerd op {{ formatDateTime(d.verified_at) }}</template></p>
          </div>
          <div class="flex items-center gap-2">
            <UiStatusBadge :status="d.status" :labels="domainStatusLabels" />
            <UiButton v-if="editable && d.status !== 'verified' && d.status !== 'disabled'" size="sm" :loading="verifying === d.id" @click="verify(d)">Nu verifiëren</UiButton>
            <UiButton v-if="can(Permission.OrganizationUpdate)" size="sm" variant="ghost" icon="trash" :aria-label="`${d.hostname} verwijderen`" @click="remove(d)" />
          </div>
        </div>

        <UiAlert v-if="d.status === 'disabled'" tone="danger" class="mt-4" title="Uitgeschakeld door EventOS">{{ d.disabled_reason }}</UiAlert>
        <div v-else-if="d.status !== 'verified'" class="mt-4 space-y-3">
          <UiAlert v-if="d.last_error" tone="warning">{{ d.last_error }}</UiAlert>
          <p class="text-sm text-slate-600">Maak bij je domeinbeheerder deze twee records aan en klik daarna op <strong>Nu verifiëren</strong>.</p>
          <div class="overflow-x-auto rounded-lg border border-slate-200">
            <table class="w-full text-left text-sm">
              <thead class="bg-slate-50 text-xs uppercase text-slate-500"><tr><th class="px-3 py-2">Type</th><th class="px-3 py-2">Naam</th><th class="px-3 py-2">Waarde</th><th class="px-3 py-2"><span class="sr-only">Kopiëren</span></th></tr></thead>
              <tbody class="divide-y divide-slate-100 font-mono text-xs">
                <tr>
                  <td class="px-3 py-2">TXT</td><td class="px-3 py-2 break-all">{{ d.verification.name }}</td><td class="px-3 py-2 break-all">{{ d.verification.value }}</td>
                  <td class="px-3 py-2"><UiButton size="sm" variant="ghost" @click="copy(d.verification.value)">Kopieer</UiButton></td>
                </tr>
                <tr v-if="d.cname_target">
                  <td class="px-3 py-2">CNAME</td><td class="px-3 py-2 break-all">{{ d.hostname }}</td><td class="px-3 py-2 break-all">{{ d.cname_target }}</td>
                  <td class="px-3 py-2"><UiButton size="sm" variant="ghost" @click="copy(d.cname_target)">Kopieer</UiButton></td>
                </tr>
              </tbody>
            </table>
          </div>
          <p class="text-xs text-slate-500">Na verificatie vraagt het platform automatisch een TLS-certificaat aan. DNS-wijzigingen kunnen enkele uren duren.</p>
        </div>
      </UiCard>
    </div>

    <UiModal v-model:open="adding" title="Domeinnaam toevoegen" description="Gebruik een subdomein dat je zelf beheert, bv. portaal.jouwfestival.be.">
      <form id="add-domain" class="space-y-4" novalidate @submit.prevent="add.run()">
        <UiAlert v-if="add.message.value" tone="danger">{{ add.message.value }}</UiAlert>
        <UiInput v-model="form.hostname" label="Domeinnaam" placeholder="portaal.jouwfestival.be" required autocomplete="off" :error="add.field('hostname')" />
        <UiSelect v-model="form.purpose" label="Gebruik" :options="purposeOptions" :error="add.field('purpose')" />
      </form>
      <template #footer>
        <UiButton variant="secondary" @click="adding = false">Annuleren</UiButton>
        <UiButton type="submit" form="add-domain" :loading="add.loading.value">Toevoegen</UiButton>
      </template>
    </UiModal>
  </div>
</template>
