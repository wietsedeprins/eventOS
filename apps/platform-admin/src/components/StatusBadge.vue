<script setup lang="ts">
import { eventStatusLabels, organizationStatusLabels, subscriptionStatusLabels, userStatusLabels } from '@eventos/web-core'
import { UiStatusBadge } from '@eventos/web-ui'

const props = defineProps<{ kind: 'organization' | 'user' | 'event' | 'subscription'; status: string }>()
const labels = { organization: organizationStatusLabels, user: userStatusLabels, event: eventStatusLabels, subscription: subscriptionStatusLabels }[props.kind]
</script>

<template>
  <UiStatusBadge :status :labels />
</template>
