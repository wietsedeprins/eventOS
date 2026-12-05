<script setup lang="ts">
import { UiButton, UiCard, UiEmptyState } from '@eventos/web-ui'
</script>

<template>
  <UiCard :padded="false">
    <UiEmptyState icon="shield" title="Geen toegang" description="Je rol in deze organisatie geeft geen toegang tot deze pagina. Vraag het aan een organisatiebeheerder.">
      <UiButton variant="secondary" :to="{ name: 'dashboard', params: { org: $route.params.org } }">Naar het dashboard</UiButton>
    </UiEmptyState>
  </UiCard>
</template>
