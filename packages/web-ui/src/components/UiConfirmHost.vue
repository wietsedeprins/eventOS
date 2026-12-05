<script setup lang="ts">
import { computed, ref, watch } from 'vue'
import { useConfirm } from '../composables/useConfirm'
import UiButton from './UiButton.vue'
import UiModal from './UiModal.vue'
import UiTextarea from './UiTextarea.vue'

const { pending, settle } = useConfirm()
const reason = ref('')
const open = computed({
  get: () => pending.value !== null,
  set: (value) => {
    if (!value) settle(false)
  },
})

watch(pending, () => (reason.value = ''))
const blocked = computed(() => !!pending.value?.reason?.required && reason.value.trim() === '')
</script>

<template>
  <UiModal v-if="pending" v-model:open="open" :title="pending.title" size="sm">
    <p class="text-sm text-slate-600">{{ pending.message }}</p>
    <div v-if="pending.reason" class="mt-4">
      <UiTextarea v-model="reason" :label="pending.reason.label" :required="pending.reason.required" :rows="3" />
    </div>
    <template #footer>
      <UiButton variant="secondary" @click="settle(false)">Annuleren</UiButton>
      <UiButton :variant="pending.tone === 'danger' ? 'danger' : 'primary'" :disabled="blocked" @click="settle(true, reason.trim())">
        {{ pending.confirmLabel ?? 'Bevestigen' }}
      </UiButton>
    </template>
  </UiModal>
</template>
