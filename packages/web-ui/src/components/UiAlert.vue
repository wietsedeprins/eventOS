<script setup lang="ts">
import UiIcon from './UiIcon.vue'

withDefaults(defineProps<{ tone?: 'info' | 'warning' | 'danger' | 'success'; title?: string }>(), { tone: 'info' })
const styles = {
  info: ['border-sky-200 bg-sky-50 text-sky-800', 'info'],
  warning: ['border-amber-200 bg-amber-50 text-amber-900', 'alert'],
  danger: ['border-red-200 bg-red-50 text-red-800', 'alert'],
  success: ['border-emerald-200 bg-emerald-50 text-emerald-800', 'check'],
} as const
</script>

<template>
  <div class="flex gap-3 rounded-xl border p-4 text-sm" :class="styles[tone][0]" :role="tone === 'danger' ? 'alert' : 'status'">
    <UiIcon :name="styles[tone][1]" class="mt-0.5" />
    <div class="min-w-0 flex-1">
      <p v-if="title" class="font-semibold">{{ title }}</p>
      <div :class="title ? 'mt-0.5' : ''"><slot /></div>
    </div>
  </div>
</template>
