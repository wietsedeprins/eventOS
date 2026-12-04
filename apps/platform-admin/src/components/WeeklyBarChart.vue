<script setup lang="ts">
import { computed, ref } from 'vue'
import { formatDate, formatNumber } from '@eventos/web-core'

/**
 * One series per chart (new organizations and new users have different scales, so they
 * never share an axis). Thin bars rounded at the data end, a 2px gap between bars,
 * a hover/focus tooltip per bar and a table view for screen readers.
 */
const props = defineProps<{ title: string; points: { week: string; value: number }[] }>()

const HEIGHT = 96
const hovered = ref<number | null>(null)
const max = computed(() => Math.max(1, ...props.points.map((p) => p.value)))
const total = computed(() => props.points.reduce((sum, p) => sum + p.value, 0))
const barHeight = (value: number) => (value === 0 ? 0 : Math.max(4, (value / max.value) * HEIGHT))
const weekLabel = (week: string) => `week van ${formatDate(week)}`
const active = computed(() => (hovered.value === null ? null : (props.points[hovered.value] ?? null)))
</script>

<template>
  <figure class="min-w-0">
    <figcaption class="flex items-baseline justify-between gap-2">
      <span class="text-sm font-medium text-slate-700">{{ title }}</span>
      <span class="text-sm text-slate-500"><span class="font-semibold text-slate-900">{{ formatNumber(total) }}</span> in {{ points.length }} weken</span>
    </figcaption>

    <div class="relative mt-3" aria-hidden="true">
      <div class="flex items-end gap-0.5 border-b border-slate-200" :style="{ height: `${HEIGHT}px` }" @mouseleave="hovered = null">
        <div
          v-for="(point, i) in points"
          :key="point.week"
          class="group relative flex h-full flex-1 items-end justify-center"
          @mouseenter="hovered = i"
        >
          <div
            class="w-full max-w-5 rounded-t transition-colors"
            :class="hovered === i ? 'bg-brand' : 'bg-brand/70'"
            :style="{ height: `${barHeight(point.value)}px` }"
          />
        </div>
      </div>
      <div
        v-if="active && hovered !== null"
        class="pointer-events-none absolute -top-2 z-10 -translate-x-1/2 -translate-y-full rounded-md bg-slate-900 px-2 py-1 text-xs whitespace-nowrap text-white shadow"
        :style="{ left: `${((hovered + 0.5) / points.length) * 100}%` }"
      >
        <span class="font-semibold">{{ formatNumber(active.value) }}</span> · {{ weekLabel(active.week) }}
      </div>
      <div class="mt-1 flex justify-between text-xs text-slate-400">
        <span>{{ points[0] ? formatDate(points[0].week) : '' }}</span>
        <span>deze week</span>
      </div>
    </div>

    <table class="sr-only">
      <caption>{{ title }} per week</caption>
      <thead><tr><th scope="col">Week</th><th scope="col">Aantal</th></tr></thead>
      <tbody>
        <tr v-for="point in points" :key="point.week"><td>{{ weekLabel(point.week) }}</td><td>{{ point.value }}</td></tr>
      </tbody>
    </table>
  </figure>
</template>
