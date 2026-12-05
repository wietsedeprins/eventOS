<script setup lang="ts">
import { computed, ref, watch } from 'vue'
import { uniqueId } from '@eventos/web-ui'
import { localeLabels, type Locale, type Translated } from './experience'

/**
 * One translatable text with a tab per enabled language. The default language is marked
 * as required; languages without a translation get a dot so gaps are visible.
 */
const props = withDefaults(
  defineProps<{ label: string; locales: Locale[]; defaultLocale: Locale; required?: boolean; multiline?: boolean; rows?: number; maxlength?: number; error?: string; hint?: string }>(),
  { rows: 4 },
)
const model = defineModel<Translated>({ required: true })
const active = ref<Locale>(props.defaultLocale)
watch(() => props.locales, (list) => { if (!list.includes(active.value)) active.value = props.defaultLocale })

const id = uniqueId('translated')
const value = computed({
  get: () => model.value[active.value] ?? '',
  set: (text: string) => (model.value = { ...model.value, [active.value]: text }),
})
const missing = (l: Locale) => !(model.value[l] ?? '').trim()
</script>

<template>
  <div class="space-y-1.5">
    <div class="flex flex-wrap items-center justify-between gap-2">
      <label :for="id" class="block text-sm font-medium text-slate-700">
        {{ label }}<span v-if="required" class="text-red-600" aria-hidden="true"> *</span>
        <span class="sr-only"> ({{ localeLabels[active] }})</span>
      </label>
      <div v-if="locales.length > 1" role="tablist" :aria-label="`Taal van ${label}`" class="flex gap-1">
        <button
          v-for="l in locales"
          :key="l"
          type="button"
          role="tab"
          :aria-selected="active === l"
          :title="localeLabels[l] + (missing(l) ? ' — nog niet vertaald' : '')"
          class="relative min-h-8 min-w-10 rounded-md px-2 text-xs font-semibold uppercase focus-visible:outline-2 focus-visible:outline-brand"
          :class="active === l ? 'bg-brand text-white' : 'bg-slate-100 text-slate-600 hover:bg-slate-200'"
          @click="active = l"
        >
          {{ l }}
          <span v-if="missing(l)" class="absolute -top-0.5 -right-0.5 size-2 rounded-full" :class="l === defaultLocale && required ? 'bg-red-500' : 'bg-amber-400'" aria-hidden="true" />
          <span v-if="missing(l)" class="sr-only"> (leeg)</span>
        </button>
      </div>
    </div>
    <textarea
      v-if="multiline"
      :id="id"
      v-model="value"
      :rows
      :maxlength
      :lang="active"
      :aria-invalid="!!error || undefined"
      :aria-describedby="error ? `${id}-error` : hint ? `${id}-hint` : undefined"
      class="block w-full rounded-lg border border-slate-300 px-3 py-2 text-sm shadow-sm focus:border-brand focus:ring-2 focus:ring-brand/30 focus:outline-none"
    />
    <input
      v-else
      :id="id"
      v-model="value"
      type="text"
      :maxlength
      :lang="active"
      :aria-invalid="!!error || undefined"
      :aria-describedby="error ? `${id}-error` : hint ? `${id}-hint` : undefined"
      class="block w-full rounded-lg border border-slate-300 px-3 py-2 text-sm shadow-sm focus:border-brand focus:ring-2 focus:ring-brand/30 focus:outline-none"
    />
    <p v-if="error" :id="`${id}-error`" class="text-sm text-red-600" role="alert">{{ error }}</p>
    <p v-else-if="hint" :id="`${id}-hint`" class="text-xs text-slate-500">{{ hint }}</p>
  </div>
</template>
