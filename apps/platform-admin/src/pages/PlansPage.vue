<script setup lang="ts">
import { onMounted, reactive, ref } from 'vue'
import { errorMessage, formatBps, formatMoney, type Item, type Plan } from '@eventos/web-core'
import { UiAlert, UiBadge, UiButton, UiCard, UiInput, UiModal, UiPageHeader, UiSpinner, UiSwitch, UiTextarea, useAsync, useToast } from '@eventos/web-ui'
import { api } from '../api'

const toast = useToast()
const plans = ref<Plan[] | null>(null)
const error = ref<string | null>(null)
const catalog = ref<{ modules: Record<string, { name: string; description: string }>; limits: Record<string, { name: string; description: string }> }>({ modules: {}, limits: {} })

async function load(): Promise<void> {
  try {
    const r = await api.get<{ data: Plan[]; meta?: typeof catalog.value }>('/admin/plans')
    plans.value = r.data
    if (r.meta) catalog.value = r.meta
  } catch (e) {
    error.value = errorMessage(e)
  }
}
onMounted(load)

const editing = ref<Plan | null>(null)
const open = ref(false)
const form = reactive({
  key: '', name: '', description: '' as string | null, price: '0.00', trial_days: '0', is_active: true, is_default: false,
  modules: [] as string[], limits: {} as Record<string, string>, fee: '0.00', sort_order: '0',
})

function edit(plan: Plan | null): void {
  editing.value = plan
  Object.assign(form, plan
    ? { key: plan.key, name: plan.name, description: plan.description, price: (plan.price_monthly.amount / 100).toFixed(2), trial_days: String(plan.trial_days), is_active: plan.is_active, is_default: plan.is_default }
    : { key: '', name: '', description: '', price: '0.00', trial_days: '0', is_active: true, is_default: false })
  form.modules = plan ? (plan.modules ?? Object.keys(catalog.value.modules)) : []
  form.limits = Object.fromEntries(Object.keys(catalog.value.limits).map((k) => [k, plan?.limits[k] != null ? String(plan.limits[k]) : '']))
  form.fee = ((plan?.transaction_fee_bps ?? 0) / 100).toFixed(2)
  form.sort_order = String(plan?.sort_order ?? 0)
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
    modules: form.modules,
    // Empty = unlimited.
    limits: Object.fromEntries(Object.entries(form.limits).filter(([, v]) => String(v).trim() !== '').map(([k, v]) => [k, Number(v)])),
    transaction_fee_bps: Math.round(Number(String(form.fee).replace(',', '.')) * 100),
    sort_order: Number(form.sort_order),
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

function toggleModule(key: string, on: boolean): void {
  form.modules = on ? [...new Set([...form.modules, key])] : form.modules.filter((m) => m !== key)
}
</script>

<template>
  <div>
    <UiPageHeader title="Pakketten en modules" description="De abonnementsformules: prijs, modules, limieten en transactiekost. Uitzonderingen per klant stel je in bij de klant.">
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
          <li v-for="(value, key) in plan.limits" :key="key">{{ catalog.limits[key]?.name ?? key }}: <span class="font-medium text-slate-900">{{ value }}</span></li>
          <li v-if="plan.transaction_fee_bps">Transactiekost: <span class="font-medium text-slate-900">{{ formatBps(plan.transaction_fee_bps) }}</span></li>
        </ul>
        <div class="mt-3 flex flex-wrap gap-1">
          <UiBadge v-for="(m, key) in catalog.modules" :key="key" :tone="plan.modules == null || plan.modules.includes(String(key)) ? 'brand' : 'neutral'">
            <span :class="plan.modules == null || plan.modules.includes(String(key)) ? '' : 'line-through'">{{ m.name }}</span>
          </UiBadge>
        </div>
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
 <fieldset class="space-y-2">
          <legend class="text-sm font-medium text-slate-700">Modules</legend>
          <label v-for="(m, key) in catalog.modules" :key="key" class="flex items-start gap-2 text-sm">
            <input type="checkbox" class="mt-0.5 rounded border-slate-300" :checked="form.modules.includes(String(key))" @change="toggleModule(String(key), ($event.target as HTMLInputElement).checked)" />
            <span><span class="font-medium">{{ m.name }}</span><span class="block text-xs text-slate-500">{{ m.description }}</span></span>
          </label>
        </fieldset>
        <div class="grid gap-4 sm:grid-cols-3">
          <UiInput v-for="(l, key) in catalog.limits" :key="key" v-model="form.limits[key]" :label="l.name" type="number" min="0" placeholder="Onbeperkt" :error="save.field(`limits.${key}`)" />
        </div>
        <div class="grid gap-4 sm:grid-cols-2">
          <UiInput v-model="form.fee" label="Transactiekost (%)" inputmode="decimal" hint="Op het netto kassavolume, bv. 1,50." :error="save.field('transaction_fee_bps')" />
          <UiInput v-model="form.sort_order" label="Volgorde" type="number" min="0" :error="save.field('sort_order')" />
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
