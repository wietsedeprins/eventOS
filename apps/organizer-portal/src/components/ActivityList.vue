<script setup lang="ts">
import { auditLabel, formatDateTime, formatRelative, type AuditEntry } from '@eventos/web-core'

defineProps<{ entries: AuditEntry[] }>()
</script>

<template>
  <ol class="divide-y divide-slate-100">
    <li v-for="entry in entries" :key="entry.id" class="flex items-start gap-3 py-3">
      <span class="mt-1.5 size-2 shrink-0 rounded-full bg-brand/60" aria-hidden="true" />
      <div class="min-w-0 flex-1">
        <p class="text-sm text-slate-800">
          <span class="font-medium">{{ entry.actor.name ?? (entry.actor.type === 'system' ? 'Systeem' : 'Onbekend') }}</span>
          · {{ auditLabel(entry.action) }}
        </p>
        <p class="text-xs text-slate-500" :title="formatDateTime(entry.created_at)">{{ formatRelative(entry.created_at) }}</p>
      </div>
    </li>
  </ol>
</template>
