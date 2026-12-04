<script setup lang="ts">
import UiField from './UiField.vue'
import { controlClasses } from './controlClasses'

defineOptions({ inheritAttrs: false })
defineProps<{ label?: string; hint?: string; error?: string; required?: boolean; type?: string; id?: string }>()
const model = defineModel<string | number | null>()
</script>

<template>
  <UiField v-slot="{ id: fieldId, describedby, invalid }" :label :hint :error :required :id>
    <input
      v-bind="$attrs"
      :id="fieldId"
      v-model="model"
      :type="type ?? 'text'"
      :required
      :aria-invalid="invalid || undefined"
      :aria-describedby="describedby"
      :class="controlClasses(invalid)"
    />
  </UiField>
</template>
