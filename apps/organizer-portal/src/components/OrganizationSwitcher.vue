<script setup lang="ts">
import { computed, ref } from 'vue'
import { organizationStatusLabels } from '@eventos/web-core'
import { UiAvatar, UiIcon } from '@eventos/web-ui'
import { current, organizations } from '../organizations'

const open = ref(false)
const org = computed(() => current.value?.organization)
const name = computed(() => org.value?.branding?.display_name || org.value?.name || '')
</script>

<template>
  <div v-if="org" class="relative">
    <button
      type="button"
      class="flex w-full items-center gap-3 rounded-xl border border-slate-200 p-2 text-left hover:bg-slate-50"
      :aria-expanded="open"
      aria-haspopup="listbox"
      @click="open = !open"
    >
      <UiAvatar :name :src="org.branding?.logo_url" square />
      <span class="min-w-0 flex-1">
        <span class="block truncate text-sm font-semibold text-slate-900">{{ name }}</span>
        <span class="block truncate text-xs text-slate-500">{{ organizationStatusLabels[org.status] }}</span>
      </span>
      <UiIcon name="chevron-down" :size="16" class="text-slate-400" />
    </button>
    <div v-if="open" class="fixed inset-0 z-10" @click="open = false" />
    <div v-if="open" class="absolute top-full left-0 z-20 mt-2 w-full rounded-xl border border-slate-200 bg-white p-1 shadow-lg" role="listbox">
      <RouterLink
        v-for="item in organizations"
        :key="item.organization.id"
        :to="{ name: 'dashboard', params: { org: item.organization.id } }"
        role="option"
        :aria-selected="item.organization.id === org.id"
        class="flex items-center gap-2 rounded-lg px-2 py-2 text-sm hover:bg-slate-100"
        @click="open = false"
      >
        <UiAvatar :name="item.organization.name" :src="item.organization.branding?.logo_url" size="sm" square />
        <span class="flex-1 truncate">{{ item.organization.name }}</span>
        <UiIcon v-if="item.organization.id === org.id" name="check" :size="16" class="text-brand" />
      </RouterLink>
      <RouterLink :to="{ name: 'organizations' }" class="mt-1 flex items-center gap-2 rounded-lg border-t border-slate-100 px-2 py-2 text-sm text-slate-600 hover:bg-slate-100" @click="open = false">
        <UiIcon name="plus" :size="16" />Organisaties beheren
      </RouterLink>
    </div>
  </div>
</template>
