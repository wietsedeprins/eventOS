<script setup lang="ts" generic="T extends Record<string, any>">
/**
 * Generic table. Cells render `row[column.key]` unless a `cell-<key>` slot is given.
 * On small screens the table scrolls horizontally; columns can be hidden with hideOnMobile.
 */
import type { TableColumn } from '../types'
import UiSpinner from './UiSpinner.vue'

defineProps<{ columns: TableColumn[]; rows: T[]; rowKey: keyof T; loading?: boolean; clickable?: boolean; caption?: string }>()
defineEmits<{ rowClick: [row: T] }>()
</script>

<template>
  <div class="overflow-x-auto">
    <table class="min-w-full divide-y divide-slate-200 text-sm">
      <caption v-if="caption" class="sr-only">{{ caption }}</caption>
      <thead class="bg-slate-50/80">
        <tr>
          <th
            v-for="column in columns"
            :key="column.key"
            scope="col"
            class="px-4 py-2.5 text-xs font-semibold tracking-wide whitespace-nowrap text-slate-500 uppercase"
            :class="[column.align === 'right' ? 'text-right' : 'text-left', column.hideOnMobile ? 'hidden md:table-cell' : '', column.class]"
          >
            {{ column.label }}
          </th>
        </tr>
      </thead>
      <tbody class="divide-y divide-slate-100 bg-white">
        <tr
          v-for="row in rows"
          :key="String(row[rowKey])"
          :class="clickable ? 'cursor-pointer hover:bg-slate-50' : ''"
          :tabindex="clickable ? 0 : undefined"
          @click="clickable && $emit('rowClick', row)"
          @keydown.enter="clickable && $emit('rowClick', row)"
        >
          <td
            v-for="column in columns"
            :key="column.key"
            class="px-4 py-3 align-middle text-slate-700"
            :class="[column.align === 'right' ? 'text-right' : '', column.hideOnMobile ? 'hidden md:table-cell' : '', column.class]"
          >
            <slot :name="`cell-${column.key}`" :row="row" :value="row[column.key]">{{ row[column.key] ?? '—' }}</slot>
          </td>
        </tr>
        <tr v-if="!loading && rows.length === 0">
          <td :colspan="columns.length" class="px-4 py-10 text-center text-sm text-slate-500">
            <slot name="empty">Geen resultaten.</slot>
          </td>
        </tr>
        <tr v-if="loading && rows.length === 0">
          <td :colspan="columns.length" class="px-4 py-10 text-center text-slate-400"><UiSpinner /></td>
        </tr>
      </tbody>
    </table>
  </div>
</template>
