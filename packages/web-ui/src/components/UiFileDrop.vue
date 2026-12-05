<script setup lang="ts">
/** Drag-and-drop or click-to-select for a single file, with client-side type/size checks (the server checks again). */
import { ref } from 'vue'
import UiIcon from './UiIcon.vue'

const props = withDefaults(
  defineProps<{ accept: string[]; maxBytes: number; label?: string; hint?: string; disabled?: boolean }>(),
  { label: 'Sleep een bestand hierheen of klik om te kiezen' },
)
const emit = defineEmits<{ select: [file: File]; reject: [message: string] }>()

const input = ref<HTMLInputElement>()
const dragging = ref(false)

function check(file: File | undefined): void {
  if (!file) return
  if (!props.accept.includes(file.type)) {
    emit('reject', 'Dit bestandstype is niet toegelaten.')
    return
  }
  if (file.size > props.maxBytes) {
    emit('reject', `Het bestand is te groot (max. ${Math.round(props.maxBytes / 1024 / 1024)} MB).`)
    return
  }
  emit('select', file)
}

function onDrop(event: DragEvent): void {
  dragging.value = false
  if (!props.disabled) check(event.dataTransfer?.files[0])
}

function onChange(event: Event): void {
  const target = event.target as HTMLInputElement
  check(target.files?.[0])
  target.value = ''
}
</script>

<template>
  <div
    class="flex flex-col items-center justify-center gap-2 rounded-xl border-2 border-dashed px-6 py-8 text-center transition-colors"
    :class="[dragging ? 'border-brand bg-brand/5' : 'border-slate-300 bg-slate-50', disabled ? 'opacity-60' : 'cursor-pointer hover:border-brand/60']"
    role="button"
    tabindex="0"
    :aria-disabled="disabled || undefined"
    @click="!disabled && input?.click()"
    @keydown.enter.prevent="!disabled && input?.click()"
    @keydown.space.prevent="!disabled && input?.click()"
    @dragover.prevent="dragging = true"
    @dragleave.prevent="dragging = false"
    @drop.prevent="onDrop"
  >
    <UiIcon name="upload" :size="28" class="text-slate-400" />
    <p class="text-sm font-medium text-slate-700">{{ label }}</p>
    <p v-if="hint" class="text-xs text-slate-500">{{ hint }}</p>
    <input ref="input" type="file" class="sr-only" :accept="accept.join(',')" :disabled tabindex="-1" @change="onChange" />
  </div>
</template>
