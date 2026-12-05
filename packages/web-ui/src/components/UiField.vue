<script setup lang="ts">
/** Label + hint + validation message around any form control. The control receives `id` and `describedby` via the slot. */
import { computed } from 'vue'
import { uniqueId } from '../composables/useId'

const props = defineProps<{ label?: string; hint?: string; error?: string; required?: boolean; id?: string }>()
const fieldId = computed(() => props.id ?? uniqueId('field'))
const describedBy = computed(() => (props.error ? `${fieldId.value}-error` : props.hint ? `${fieldId.value}-hint` : undefined))
</script>

<template>
  <div class="space-y-1.5">
    <label v-if="label" :for="fieldId" class="block text-sm font-medium text-slate-700">
      {{ label }}<span v-if="required" class="text-red-600" aria-hidden="true"> *</span>
    </label>
    <slot :id="fieldId" :describedby="describedBy" :invalid="!!error" />
    <p v-if="error" :id="`${fieldId}-error`" class="text-sm text-red-600" role="alert">{{ error }}</p>
    <p v-else-if="hint" :id="`${fieldId}-hint`" class="text-xs text-slate-500">{{ hint }}</p>
  </div>
</template>
