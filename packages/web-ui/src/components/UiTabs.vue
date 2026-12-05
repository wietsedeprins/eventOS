<script setup lang="ts">
import type { RouteLocationRaw } from 'vue-router'
import { RouterLink } from 'vue-router'

defineProps<{ tabs: { label: string; to: RouteLocationRaw; exact?: boolean }[] }>()
</script>

<template>
  <nav class="-mb-px flex gap-6 overflow-x-auto border-b border-slate-200" aria-label="Tabs">
    <RouterLink
      v-for="tab in tabs"
      :key="tab.label"
      v-slot="{ href, navigate, isActive, isExactActive }"
      :to="tab.to"
      custom
    >
      <a
        :href
        class="border-b-2 px-1 pb-3 text-sm font-medium whitespace-nowrap"
        :class="(tab.exact ? isExactActive : isActive) ? 'border-brand text-brand' : 'border-transparent text-slate-500 hover:border-slate-300 hover:text-slate-700'"
        :aria-current="(tab.exact ? isExactActive : isActive) ? 'page' : undefined"
        @click="navigate"
        >{{ tab.label }}</a
      >
    </RouterLink>
  </nav>
</template>
