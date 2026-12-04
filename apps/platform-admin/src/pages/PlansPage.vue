<script setup lang="ts">
import { onMounted, reactive, ref } from 'vue'
import { errorMessage, formatMoney, type Item, type Plan } from '@eventos/web-core'
import { UiAlert, UiBadge, UiButton, UiCard, UiInput, UiModal, UiPageHeader, UiSpinner, UiSwitch, UiTextarea, useAsync, useToast } from '@eventos/web-ui'
import { api } from '../api'

const toast = useToast()
const plans = ref<Plan[] | null>(null)
const error = ref<string | null>(null)

async function load(): Promise<void> {
  try {
    plans.value = (await api.get<{ data: Plan[] }>('/admin/plans')).data
  } catch (e) {
    error.value = errorMessage(e)
  }
}
onMounted(load)

const editing = ref<Plan | null>(null)
const open = ref(false)
const form = reactive({ key: '', name: '', description: '' as string | null, price: '0.00', trial_days: '0', is_active: true, is_default: false })

function edit(plan: Plan | null): void {
  editing.value = plan
  Object.assign(form, plan
    ? { key: plan.key, name: plan.name, description: plan.description, price: (plan.price_monthly.amount / 100).toFixed(2), trial_days: String(plan.trial_days), is_active: plan.is_active, is_default: plan.is_default }
    : { key: '', name: '', description: '', price: '0.00', trial_days: '0', is_active: true, is_default: false })
  open.value = true
}

const save = useAsync(async () => {
  const payload = {
    name: form.name,
    description: form.description || null,
    price_monthly: Math.round(Number(String(form.price).replace(',', '.')) * 100),
    trial_days: Number(form.trial_days),
    is_active: form.is_active,
    is_default: form.is_default,
  }
  if (editing.value) {
    await api.patch<Item<Plan>>(`/admin/plans/${editing.value.id}`, payload)
  } else {
    await api.post<Item<Plan>>('/admin/plans', { ...payload, key: form.key })
  }
  open.value = false
  toast.success('Plan bewaard.')
  await load()
})

const limitLabels: Record<string, string> = { max_events: 'Max. evenementen', max_members: 'Max. leden' }
</script>

<template>
  <div>
    <UiPageHeader title="Plannen" description="De abonnementsformules die organisaties kunnen hebben.">
      <template #actions><UiButton icon="plus" @click="edit(null)">Nieuw plan</UiButton></template>
    </UiPageHeader>

    <UiAlert v-if="error" tone="danger">{{ error }}</UiAlert>
    <div v-else-if="!plans" class="flex justify-center py-20 text-slate-400"><UiSpinner :size="28" /></div>
    <div v-else class="grid gap-4 md:grid-cols-2 xl:grid-cols-3">
      <UiCard v-for="plan in plans" :key="plan.id" class="min-w-0">
        <div class="flex items-start justify-between gap-2">
          <div>
            <p class="text-lg font-semibold text-slate-900">{{ plan.name }}</p>
            <p class="font-mono text-xs text-slate-400">{{ plan.key }}</p>
          </div>
          <div class="flex flex-wrap justify-end gap-1">
            <UiBadge v-if="plan.is_default" tone="info">Standaard</UiBadge>
            <UiBadge :tone="plan.is_active ? 'success' : 'neutral'">{{ plan.is_active ? 'Actief' : 'Inactief' }}</UiBadge>
          </div>
        </div>
        <p class="mt-3 text-2xl font-semibold text-slate-900">
          {{ formatMoney(plan.price_monthly.amount, plan.price_monthly.currency) }}<span class="text-sm font-normal text-slate-500"> / maand</span>
        </p>
        <p v-if="plan.description" class="mt-2 text-sm text-slate-600">{{ plan.description }}</p>
        <ul class="mt-4 space-y-1 text-sm text-slate-600">
          <li v-if="plan.trial_days">{{ plan.trial_days }} dagen proefperiode</li>
          <li v-for="(value, key) in plan.limits" :key="key">{{ limitLabels[key] ?? key }}: <span class="font-medium text-slate-900">{{ value }}</span></li>
        </ul>
        <template #footer><UiButton size="sm" variant="secondary" icon="pencil" @click="edit(plan)">Bewerken</UiButton></template>
      </UiCard>
    </div>

    <UiModal v-model:open="open" :title="editing ? `Plan ${editing.name} bewerken` : 'Nieuw plan'">
      <form id="plan-form" class="space-y-4" novalidate @submit.prevent="save.run()">
        <UiAlert v-if="save.message.value" tone="danger">{{ save.message.value }}</UiAlert>
        <UiInput v-if="!editing" v-model="form.key" label="Sleutel" hint="Kleine letters, cijfers en _ (niet meer te wijzigen)." required :error="save.field('key')" />
        <UiInput v-model="form.name" label="Naam" required :error="save.field('name')" />
        <UiTextarea v-model="form.description" label="Omschrijving" :rows="2" :error="save.field('description')" />
        <div class="grid gap-4 sm:grid-cols-2">
          <UiInput v-model="form.price" label="Prijs per maand (EUR)" inputmode="decimal" required :error="save.field('price_monthly')" />
          <UiInput v-model="form.trial_days" label="Proefperiode (dagen)" type="number" min="0" :error="save.field('trial_days')" />
        </div>
        <UiSwitch v-model="form.is_active" label="Actief" description="Inactieve plannen kunnen niet meer toegekend worden." />
        <UiSwitch v-model="form.is_default" label="Standaardplan" description="Nieuwe organisaties starten op dit plan." />
      </form>
      <template #footer>
        <UiButton variant="secondary" @click="open = false">Annuleren</UiButton>
        <UiButton type="submit" form="plan-form" :loading="save.loading.value">Bewaren</UiButton>
      </template>
    </UiModal>
  </div>
</template>
