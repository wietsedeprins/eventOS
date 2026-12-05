<script setup lang="ts">
/** Debounced search field. */
import { ref, watch } from 'vue'
import UiIcon from './UiIcon.vue'

const props = withDefaults(defineProps<{ placeholder?: string; delay?: number }>(), { placeholder: 'Zoeken…', delay: 300 })
const model = defineModel<string>({ default: '' })
const text = ref(model.value)
let timer: ReturnType<typeof setTimeout> | undefined

watch(text, (value) => {
  clearTimeout(timer)
  timer = setTimeout(() => (model.value = value.trim()), props.delay)
})
</script>

<template>
  <label class="relative block w-full sm:w-72">
    <span class="sr-only">{{ placeholder }}</span>
    <UiIcon name="search" :size="16" class="pointer-events-none absolute top-1/2 left-3 -translate-y-1/2 text-slate-400" />
    <input
      v-model="text"
      type="search"
      :placeholder
      class="block w-full rounded-lg border border-slate-300 bg-white py-2 pr-3 pl-9 text-sm shadow-sm placeholder:text-slate-400 focus:border-brand focus:ring-2 focus:ring-brand/20 focus:outline-none"
    />
  </label>
</template>
