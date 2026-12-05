<script setup lang="ts">
import { eventStatusLabels, type EventStatus } from '@eventos/web-core'
import { UiStatusBadge } from '@eventos/web-ui'

defineProps<{ status: EventStatus }>()
</script>

<template>
  <UiStatusBadge :status :labels="eventStatusLabels" />
</template>
