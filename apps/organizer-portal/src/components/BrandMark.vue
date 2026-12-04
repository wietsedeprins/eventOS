<script setup lang="ts">
import { platform } from '../platform'

defineProps<{ subtitle?: string }>()
</script>

<template>
  <div class="flex items-center gap-2.5">
    <span class="inline-flex size-9 items-center justify-center rounded-xl bg-brand text-brand-contrast shadow-sm">
      <svg viewBox="0 0 32 32" class="size-5" aria-hidden="true"><path d="M10 9h12v3h-8.5v2.5H21v3h-7.5V20H22v3H10z" fill="currentColor" /></svg>
    </span>
    <div class="leading-tight">
      <p class="font-semibold text-slate-900">{{ platform.platform_name }}</p>
      <p v-if="subtitle" class="text-xs text-slate-500">{{ subtitle }}</p>
    </div>
  </div>
</template>
