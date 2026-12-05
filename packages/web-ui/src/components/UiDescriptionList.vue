<script setup lang="ts">
import type { DescriptionItem } from '../types'

defineProps<{ items: DescriptionItem[]; columns?: 1 | 2 }>()
</script>

<template>
  <dl class="grid gap-x-6 gap-y-4" :class="columns === 2 ? 'sm:grid-cols-2' : ''">
    <div v-for="item in items" :key="item.label">
      <dt class="text-xs font-medium tracking-wide text-slate-500 uppercase">{{ item.label }}</dt>
      <dd class="mt-1 text-sm break-words text-slate-900">{{ item.value ?? '—' }}</dd>
    </div>
  </dl>
</template>
