<script setup lang="ts">
import { uniqueId } from '../composables/useId'

defineProps<{ label: string; description?: string; disabled?: boolean }>()
const model = defineModel<boolean>({ default: false })
const id = uniqueId('switch')
</script>

<template>
  <div class="flex items-start justify-between gap-4">
    <div>
      <label :for="id" class="text-sm font-medium text-slate-800">{{ label }}</label>
      <p v-if="description" class="text-sm text-slate-500">{{ description }}</p>
    </div>
    <button
      :id
      type="button"
      role="switch"
      :aria-checked="model"
      :disabled
      class="relative inline-flex h-6 w-11 shrink-0 rounded-full transition-colors disabled:opacity-50"
      :class="model ? 'bg-brand' : 'bg-slate-300'"
      @click="model = !model"
    >
      <span class="absolute top-0.5 left-0.5 size-5 rounded-full bg-white shadow transition-transform" :class="model ? 'translate-x-5' : ''" />
    </button>
  </div>
</template>
