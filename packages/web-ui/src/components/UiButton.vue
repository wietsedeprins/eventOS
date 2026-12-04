<script setup lang="ts">
import { computed } from 'vue'
import { RouterLink, type RouteLocationRaw } from 'vue-router'
import type { IconName } from '../icons'
import UiIcon from './UiIcon.vue'
import UiSpinner from './UiSpinner.vue'

const props = withDefaults(
  defineProps<{
    variant?: 'primary' | 'secondary' | 'ghost' | 'danger'
    size?: 'sm' | 'md'
    type?: 'button' | 'submit' | 'reset'
    to?: RouteLocationRaw
    href?: string
    icon?: IconName
    loading?: boolean
    disabled?: boolean
    block?: boolean
  }>(),
  { variant: 'primary', size: 'md', type: 'button' },
)

const classes = computed(() => [
  'inline-flex items-center justify-center gap-2 rounded-lg font-medium transition-colors',
  'disabled:cursor-not-allowed disabled:opacity-60 aria-disabled:pointer-events-none aria-disabled:opacity-60',
  props.size === 'sm' ? 'h-8 px-3 text-sm' : 'h-10 px-4 text-sm',
  props.block ? 'w-full' : '',
  {
    primary: 'bg-brand text-brand-contrast shadow-sm hover:brightness-110',
    secondary: 'border border-slate-300 bg-white text-slate-700 shadow-sm hover:bg-slate-50',
    ghost: 'text-slate-600 hover:bg-slate-100 hover:text-slate-900',
    danger: 'bg-red-600 text-white shadow-sm hover:bg-red-700',
  }[props.variant],
])

const inactive = computed(() => props.disabled || props.loading)
</script>

<template>
  <RouterLink v-if="to" :to="to" :class="classes" :aria-disabled="inactive || undefined">
    <UiIcon v-if="icon" :name="icon" :size="16" />
    <slot />
  </RouterLink>
  <a v-else-if="href" :href="href" :class="classes">
    <UiIcon v-if="icon" :name="icon" :size="16" />
    <slot />
  </a>
  <button v-else :type="type" :class="classes" :disabled="inactive" :aria-busy="loading || undefined">
    <UiSpinner v-if="loading" :size="16" />
    <UiIcon v-else-if="icon" :name="icon" :size="16" />
    <slot />
  </button>
</template>
