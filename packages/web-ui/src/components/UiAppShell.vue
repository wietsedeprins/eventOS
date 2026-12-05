<script setup lang="ts">
/**
 * SaaS dashboard layout: fixed sidebar on desktop, slide-over drawer on mobile.
 * Slots: brand (sidebar header), sidebar-footer (e.g. user card), topbar (right side), default (page).
 */
import { ref, watch } from 'vue'
import { RouterLink, useRoute } from 'vue-router'
import type { NavItem } from '../types'
import UiIcon from './UiIcon.vue'

defineProps<{ navigation: { title?: string; items: NavItem[] }[] }>()

const drawer = ref(false)
const route = useRoute()
watch(() => route.fullPath, () => (drawer.value = false))
</script>

<template>
  <div class="min-h-dvh">
    <a href="#main" class="sr-only z-50 rounded bg-white px-3 py-2 focus:not-sr-only focus:fixed focus:top-2 focus:left-2">Naar inhoud</a>

    <!-- Mobile drawer -->
    <div v-if="drawer" class="fixed inset-0 z-40 lg:hidden" role="dialog" aria-modal="true" aria-label="Navigatie">
      <div class="absolute inset-0 bg-slate-900/40" @click="drawer = false" />
      <div class="relative flex h-full w-72 max-w-[85%] flex-col bg-white shadow-xl">
        <button type="button" class="absolute top-4 right-3 rounded p-1 text-slate-500" aria-label="Menu sluiten" @click="drawer = false">
          <UiIcon name="x" />
        </button>
        <div class="px-5 pt-5 pb-4"><slot name="brand" /></div>
        <nav class="flex-1 overflow-y-auto px-3 pb-4">
          <template v-for="(group, gi) in navigation" :key="gi">
            <p v-if="group.title" class="mt-4 mb-1 px-3 text-xs font-semibold tracking-wide text-slate-400 uppercase">{{ group.title }}</p>
            <RouterLink
              v-for="item in group.items"
              :key="item.label"
              :to="item.to"
              class="flex items-center gap-3 rounded-lg px-3 py-2 text-sm font-medium text-slate-600 hover:bg-slate-100"
              :exact-active-class="item.exact ? 'bg-brand/10 text-brand' : ''"
              :active-class="item.exact ? '' : 'bg-brand/10 text-brand'"
            >
              <UiIcon :name="item.icon" />{{ item.label }}
            </RouterLink>
          </template>
        </nav>
        <div class="border-t border-slate-100 p-3"><slot name="sidebar-footer" /></div>
      </div>
    </div>

    <!-- Desktop sidebar -->
    <aside class="fixed inset-y-0 left-0 hidden w-64 flex-col border-r border-slate-200 bg-white lg:flex">
      <div class="px-5 pt-6 pb-4"><slot name="brand" /></div>
      <nav class="flex-1 overflow-y-auto px-3 pb-4" aria-label="Hoofdnavigatie">
        <template v-for="(group, gi) in navigation" :key="gi">
          <p v-if="group.title" class="mt-5 mb-1 px-3 text-xs font-semibold tracking-wide text-slate-400 uppercase">{{ group.title }}</p>
          <RouterLink
            v-for="item in group.items"
            :key="item.label"
            :to="item.to"
            class="group flex items-center gap-3 rounded-lg px-3 py-2 text-sm font-medium text-slate-600 transition-colors hover:bg-slate-100 hover:text-slate-900"
            :exact-active-class="item.exact ? 'bg-brand/10 !text-brand' : ''"
            :active-class="item.exact ? '' : 'bg-brand/10 !text-brand'"
          >
            <UiIcon :name="item.icon" />{{ item.label }}
          </RouterLink>
        </template>
      </nav>
      <div class="border-t border-slate-100 p-3"><slot name="sidebar-footer" /></div>
    </aside>

    <div class="lg:pl-64">
      <header class="sticky top-0 z-30 flex h-16 items-center gap-3 border-b border-slate-200 bg-white/90 px-4 backdrop-blur sm:px-6">
        <button type="button" class="-ml-1 rounded-lg p-2 text-slate-600 hover:bg-slate-100 lg:hidden" aria-label="Menu openen" @click="drawer = true">
          <UiIcon name="menu" />
        </button>
        <div class="min-w-0 flex-1"><slot name="topbar-left" /></div>
        <div class="flex items-center gap-2"><slot name="topbar" /></div>
      </header>
      <slot name="banner" />
      <main id="main" class="mx-auto w-full max-w-7xl px-4 py-6 sm:px-6 lg:px-8 lg:py-8">
        <slot />
      </main>
    </div>
  </div>
</template>
