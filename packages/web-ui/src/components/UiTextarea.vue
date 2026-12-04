<script setup lang="ts">
import UiField from './UiField.vue'
import { controlClasses } from './controlClasses'

defineOptions({ inheritAttrs: false })
defineProps<{ label?: string; hint?: string; error?: string; required?: boolean; rows?: number }>()
const model = defineModel<string | null>()
</script>

<template>
  <UiField v-slot="{ id, describedby, invalid }" :label :hint :error :required>
    <textarea
      v-bind="$attrs"
      :id
      v-model="model"
      :rows="rows ?? 4"
      :required
      :aria-invalid="invalid || undefined"
      :aria-describedby="describedby"
      :class="controlClasses(invalid)"
    />
  </UiField>
</template>
