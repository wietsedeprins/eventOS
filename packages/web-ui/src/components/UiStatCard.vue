<script setup lang="ts">
import type { RouteLocationRaw } from 'vue-router'
import { RouterLink } from 'vue-router'
import type { IconName } from '../icons'
import UiIcon from './UiIcon.vue'

defineProps<{ label: string; value: string | number; hint?: string; icon?: IconName; to?: RouteLocationRaw }>()
</script>

<template>
  <component
    :is="to ? RouterLink : 'div'"
    :to="to"
    class="group flex items-start gap-4 rounded-xl border border-slate-200 bg-white p-5 shadow-sm transition-colors"
    :class="to ? 'hover:border-brand/40' : ''"
  >
    <div v-if="icon" class="rounded-lg bg-brand/10 p-2.5 text-brand">
      <UiIcon :name="icon" :size="22" />
    </div>
    <div class="min-w-0">
      <p class="text-sm font-medium text-slate-500">{{ label }}</p>
      <p class="mt-1 text-2xl font-semibold tracking-tight text-slate-900 tabular-nums">{{ value }}</p>
      <p v-if="hint" class="mt-1 truncate text-xs text-slate-500">{{ hint }}</p>
    </div>
  </component>
</template>
