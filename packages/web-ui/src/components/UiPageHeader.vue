<script setup lang="ts">
import type { RouteLocationRaw } from 'vue-router'
import { RouterLink } from 'vue-router'
import UiIcon from './UiIcon.vue'

defineProps<{ title: string; description?: string; back?: { label: string; to: RouteLocationRaw } }>()
</script>

<template>
  <div class="mb-6">
    <RouterLink v-if="back" :to="back.to" class="mb-2 inline-flex items-center gap-1 text-sm text-slate-500 hover:text-slate-800">
      <UiIcon name="chevron-left" :size="16" />{{ back.label }}
    </RouterLink>
    <div class="flex flex-col gap-4 sm:flex-row sm:items-start sm:justify-between">
      <div class="min-w-0">
        <div class="flex flex-wrap items-center gap-3">
          <h1 class="text-2xl font-semibold tracking-tight text-slate-900">{{ title }}</h1>
          <slot name="badge" />
        </div>
        <p v-if="description" class="mt-1 text-sm text-slate-500">{{ description }}</p>
      </div>
      <div v-if="$slots.actions" class="flex flex-wrap items-center gap-2"><slot name="actions" /></div>
    </div>
  </div>
</template>
