<script setup lang="ts">
import { UiButton } from '@eventos/web-ui'
</script>

<template>
  <div class="flex min-h-dvh flex-col items-center justify-center px-4 text-center">
    <p class="text-sm font-semibold text-brand">404</p>
    <h1 class="mt-2 text-2xl font-semibold tracking-tight">Pagina niet gevonden</h1>
    <p class="mt-2 max-w-md text-sm text-slate-500">Deze pagina bestaat niet, of je hebt er geen toegang toe.</p>
    <UiButton class="mt-6" :to="{ name: 'dashboard' }">Naar het begin</UiButton>
  </div>
</template>
