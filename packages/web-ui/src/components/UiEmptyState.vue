<script setup lang="ts">
import type { IconName } from '../icons'
import UiIcon from './UiIcon.vue'

defineProps<{ title: string; description?: string; icon?: IconName }>()
</script>

<template>
  <div class="flex flex-col items-center px-6 py-12 text-center">
    <div class="rounded-full bg-brand/10 p-3 text-brand"><UiIcon :name="icon ?? 'info'" :size="24" /></div>
    <h3 class="mt-4 text-sm font-semibold text-slate-900">{{ title }}</h3>
    <p v-if="description" class="mt-1 max-w-sm text-sm text-slate-500">{{ description }}</p>
    <div v-if="$slots.default" class="mt-5"><slot /></div>
  </div>
</template>
