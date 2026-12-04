<script setup lang="ts">
import { UiConfirmHost, UiToaster } from '@eventos/web-ui'
</script>

<template>
  <RouterView />
  <UiToaster />
  <UiConfirmHost />
</template>
