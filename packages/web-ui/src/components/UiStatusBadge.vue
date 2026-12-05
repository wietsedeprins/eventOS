<script setup lang="ts">
import { statusTones } from '@eventos/web-core'
import UiBadge from './UiBadge.vue'

defineProps<{ status: string; labels: Record<string, string> }>()
</script>

<template>
  <UiBadge :tone="statusTones[status] ?? 'neutral'" dot>{{ labels[status] ?? status }}</UiBadge>
</template>
