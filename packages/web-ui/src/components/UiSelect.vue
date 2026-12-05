<script setup lang="ts">
import type { SelectOption } from '../types'
import UiField from './UiField.vue'
import { controlClasses } from './controlClasses'

defineOptions({ inheritAttrs: false })
defineProps<{ label?: string; hint?: string; error?: string; required?: boolean; options: SelectOption[]; placeholder?: string }>()
const model = defineModel<string | null>()
</script>

<template>
  <UiField v-slot="{ id, describedby, invalid }" :label :hint :error :required>
    <select
      v-bind="$attrs"
      :id
      v-model="model"
      :required
      :aria-invalid="invalid || undefined"
      :aria-describedby="describedby"
      :class="[controlClasses(invalid), 'pr-8']"
    >
      <option v-if="placeholder" value="" disabled>{{ placeholder }}</option>
      <option v-for="option in options" :key="option.value" :value="option.value" :disabled="option.disabled">
        {{ option.label }}
      </option>
    </select>
  </UiField>
</template>
