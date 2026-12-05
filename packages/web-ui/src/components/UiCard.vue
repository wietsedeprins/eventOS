<script setup lang="ts">
withDefaults(defineProps<{ title?: string; description?: string; padded?: boolean }>(), { padded: true })
</script>

<template>
  <section class="rounded-xl border border-slate-200 bg-white shadow-sm">
    <header
      v-if="title || $slots.header || $slots.actions"
      class="flex flex-wrap items-start justify-between gap-3 border-b border-slate-100 px-5 py-4"
    >
      <slot name="header">
        <div>
          <h2 class="text-base font-semibold text-slate-900">{{ title }}</h2>
          <p v-if="description" class="mt-0.5 text-sm text-slate-500">{{ description }}</p>
        </div>
      </slot>
      <div v-if="$slots.actions" class="flex items-center gap-2"><slot name="actions" /></div>
    </header>
    <div :class="padded ? 'p-5' : ''"><slot /></div>
    <footer v-if="$slots.footer" class="flex justify-end gap-2 border-t border-slate-100 bg-slate-50/60 px-5 py-3">
      <slot name="footer" />
    </footer>
  </section>
</template>
