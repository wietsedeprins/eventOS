<script setup lang="ts">
import UiButton from './UiButton.vue'

defineProps<{ hasMore: boolean; loading?: boolean }>()
defineEmits<{ more: [] }>()
</script>

<template>
  <div v-if="hasMore" class="flex justify-center border-t border-slate-100 p-3">
    <UiButton variant="ghost" size="sm" :loading @click="$emit('more')">Meer laden</UiButton>
  </div>
</template>
