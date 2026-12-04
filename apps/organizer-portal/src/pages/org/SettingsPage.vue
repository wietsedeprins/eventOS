<script setup lang="ts">
import { computed, onMounted, reactive, ref } from 'vue'
import { formatDate, formatMoney, organizationStatusLabels, Permission, subscriptionStatusLabels, type Item, type Organization, type Subscription } from '@eventos/web-core'
import { UiAlert, UiBadge, UiButton, UiCard, UiDescriptionList, UiInput, UiPageHeader, UiSelect, UiStatusBadge, useAsync, useToast } from '@eventos/web-ui'
import { api } from '../../api'
import { can, currentOrganization, updateOrganization } from '../../organizations'
import { countryOptions, currencyOptions, localeOptions, timezoneOptions } from '../../options'

const props = defineProps<{ org: string }>()
const toast = useToast()
const org = computed(() => currentOrganization.value!)
const editable = computed(() => can(Permission.OrganizationUpdate) && ['pending', 'active'].includes(org.value.status))
const form = reactive({
  name: org.value.name,
  legal_name: org.value.legal_name ?? '',
  vat_number: org.value.vat_number ?? '',
  country: org.value.country,
  default_currency: org.value.default_currency,
  default_timezone: org.value.default_timezone,
  default_locale: org.value.default_locale,
})
const subscription = ref<Subscription | null>(null)

onMounted(async () => {
  if (can(Permission.SubscriptionView)) {
    subscription.value = (await api.get<Item<Subscription | null>>(`/organizations/${props.org}/subscription`).catch(() => ({ data: null }))).data
  }
})

const save = useAsync(async () => {
  const payload = { ...form, legal_name: form.legal_name.trim() || null, vat_number: form.vat_number.trim().toUpperCase().replace(/[\s.]/g, '') || null }
  updateOrganization((await api.patch<Item<Organization>>(`/organizations/${props.org}`, payload)).data)
  toast.success('Instellingen opgeslagen.')
})
</script>

<template>
  <div>
    <UiPageHeader title="Instellingen" description="Gegevens van je organisatie en standaardwaarden voor nieuwe evenementen.">
      <template #badge><UiBadge :tone="org.status === 'active' ? 'success' : 'warning'">{{ organizationStatusLabels[org.status] }}</UiBadge></template>
    </UiPageHeader>

    <div class="grid gap-6 lg:grid-cols-3">
      <UiCard class="min-w-0 lg:col-span-2" title="Organisatie">
        <form id="settings" class="grid gap-4 sm:grid-cols-2" novalidate @submit.prevent="save.run()">
          <UiAlert v-if="save.message.value" tone="danger" class="sm:col-span-2">{{ save.message.value }}</UiAlert>
          <fieldset :disabled="!editable" class="contents">
            <div class="sm:col-span-2"><UiInput v-model="form.name" label="Naam" required :error="save.field('name')" /></div>
            <UiInput v-model="form.legal_name" label="Juridische naam" :error="save.field('legal_name')" />
            <UiInput v-model="form.vat_number" label="Btw-nummer" placeholder="BE0123456789" :error="save.field('vat_number')" />
            <UiSelect v-model="form.country" label="Land" :options="countryOptions" :error="save.field('country')" />
            <UiSelect v-model="form.default_locale" label="Standaardtaal" :options="localeOptions" :error="save.field('default_locale')" />
            <UiSelect v-model="form.default_timezone" label="Standaardtijdzone" :options="timezoneOptions(form.default_timezone)" :error="save.field('default_timezone')" />
            <UiSelect v-model="form.default_currency" label="Standaardmunteenheid" :options="currencyOptions" :error="save.field('default_currency')" />
          </fieldset>
        </form>
        <template v-if="editable" #footer><UiButton type="submit" form="settings" :loading="save.loading.value">Opslaan</UiButton></template>
      </UiCard>

      <div class="min-w-0 space-y-6">
        <UiCard v-if="subscription" title="Abonnement">
          <div class="mb-4 flex items-start justify-between gap-3">
            <div>
              <p class="text-lg font-semibold">{{ subscription.plan.name }}</p>
              <p class="text-sm text-slate-500">{{ formatMoney(subscription.plan.price_monthly.amount, subscription.plan.price_monthly.currency) }} / maand</p>
            </div>
            <UiStatusBadge :status="subscription.status" :labels="subscriptionStatusLabels" />
          </div>
          <UiDescriptionList
            :items="[
              { label: 'Sinds', value: formatDate(subscription.started_at) },
              { label: 'Proefperiode tot', value: subscription.trial_ends_at ? formatDate(subscription.trial_ends_at) : null },
              { label: 'Max. evenementen', value: subscription.plan.limits.max_events ?? 'Onbeperkt' },
              { label: 'Max. medewerkers', value: subscription.plan.limits.max_members ?? 'Onbeperkt' },
            ]"
          />
          <p class="mt-4 text-xs text-slate-500">Je abonnement wijzigen? Neem contact op met het platform.</p>
        </UiCard>
        <UiCard title="Technisch">
          <UiDescriptionList :items="[{ label: 'Organisatie-ID', value: org.id }, { label: 'Slug', value: org.slug }, { label: 'Aangemaakt', value: formatDate(org.created_at) }]" />
        </UiCard>
      </div>
    </div>
  </div>
</template>
