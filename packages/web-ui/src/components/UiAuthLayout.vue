<script setup lang="ts">
/** Centered card layout for login, registration and invitation pages. */
defineProps<{ title: string; subtitle?: string }>()
</script>

<template>
  <div class="flex min-h-dvh flex-col items-center justify-center bg-gradient-to-br from-slate-50 via-white to-brand/10 px-4 py-12">
    <div class="mb-8"><slot name="brand" /></div>
    <div class="w-full max-w-md rounded-2xl border border-slate-200 bg-white p-6 shadow-sm sm:p-8">
      <h1 class="text-xl font-semibold tracking-tight text-slate-900">{{ title }}</h1>
      <p v-if="subtitle" class="mt-1 text-sm text-slate-500">{{ subtitle }}</p>
      <div class="mt-6"><slot /></div>
    </div>
    <div class="mt-6 text-center text-sm text-slate-500"><slot name="footer" /></div>
  </div>
</template>
