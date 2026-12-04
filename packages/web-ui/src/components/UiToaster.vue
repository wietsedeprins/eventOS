<script setup lang="ts">
import { useToast } from '../composables/useToast'
import UiIcon from './UiIcon.vue'

const { toasts, dismiss } = useToast()
const icons = { success: 'check', error: 'alert', info: 'info' } as const
const tones = { success: 'text-emerald-600', error: 'text-red-600', info: 'text-sky-600' }
</script>

<template>
  <div aria-live="polite" class="pointer-events-none fixed inset-x-0 bottom-0 z-[60] flex flex-col items-center gap-2 p-4 sm:items-end">
    <TransitionGroup
      enter-from-class="translate-y-2 opacity-0"
      enter-active-class="transition duration-200"
      leave-to-class="opacity-0"
      leave-active-class="transition duration-150"
    >
      <div
        v-for="toast in toasts"
        :key="toast.id"
        :role="toast.tone === 'error' ? 'alert' : 'status'"
        class="pointer-events-auto flex w-full max-w-sm items-start gap-3 rounded-xl border border-slate-200 bg-white p-4 shadow-lg"
      >
        <UiIcon :name="icons[toast.tone]" :class="tones[toast.tone]" />
        <p class="flex-1 text-sm text-slate-800">{{ toast.message }}</p>
        <button type="button" class="text-slate-400 hover:text-slate-600" aria-label="Melding sluiten" @click="dismiss(toast.id)">
          <UiIcon name="x" :size="16" />
        </button>
      </div>
    </TransitionGroup>
  </div>
</template>
