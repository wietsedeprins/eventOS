<script setup lang="ts">
import { computed } from 'vue'
import { initials } from '@eventos/web-core'

const props = withDefaults(defineProps<{ name: string; src?: string | null; size?: 'sm' | 'md' | 'lg'; square?: boolean }>(), { size: 'md' })
const sizes = { sm: 'size-7 text-xs', md: 'size-9 text-sm', lg: 'size-14 text-lg' }
const text = computed(() => initials(props.name))
</script>

<template>
  <img v-if="src" :src :alt="name" class="shrink-0 bg-white object-contain" :class="[sizes[size], square ? 'rounded-lg' : 'rounded-full']" />
  <span
    v-else
    class="inline-flex shrink-0 items-center justify-center bg-brand font-semibold text-brand-contrast"
    :class="[sizes[size], square ? 'rounded-lg' : 'rounded-full']"
    aria-hidden="true"
    >{{ text }}</span
  >
</template>
