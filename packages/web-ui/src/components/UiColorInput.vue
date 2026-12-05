<script setup lang="ts">
/** Color picker + hex field. Only #RRGGBB values are emitted (no free CSS). */
import { ref, watch } from 'vue'
import { isHexColor } from '@eventos/web-core'
import UiField from './UiField.vue'
import { controlClasses } from './controlClasses'

defineProps<{ label?: string; hint?: string; error?: string }>()
const model = defineModel<string>({ required: true })
const text = ref(model.value)
const localError = ref<string>()

watch(model, (value) => {
  if (value.toUpperCase() !== text.value.toUpperCase()) text.value = value
})

function onText(value: string): void {
  text.value = value
  const normalized = value.startsWith('#') ? value : `#${value}`
  if (isHexColor(normalized)) {
    localError.value = undefined
    model.value = normalized.toUpperCase()
  } else {
    localError.value = 'Gebruik een hexadecimale kleur, bv. #E11D48.'
  }
}

function onPicker(value: string): void {
  localError.value = undefined
  model.value = value.toUpperCase()
  text.value = model.value
}
</script>

<template>
  <UiField v-slot="{ id, describedby, invalid }" :label :hint :error="error ?? localError">
    <div class="flex items-center gap-2">
      <input
        type="color"
        :value="model"
        class="h-10 w-12 shrink-0 cursor-pointer rounded-lg border border-slate-300 bg-white p-1"
        :aria-label="`${label ?? 'Kleur'} kiezen`"
        @input="onPicker(($event.target as HTMLInputElement).value)"
      />
      <input
        :id
        :value="text"
        maxlength="7"
        spellcheck="false"
        autocomplete="off"
        :aria-invalid="invalid || undefined"
        :aria-describedby="describedby"
        :class="[controlClasses(invalid), 'font-mono uppercase']"
        @input="onText(($event.target as HTMLInputElement).value)"
      />
    </div>
  </UiField>
</template>
