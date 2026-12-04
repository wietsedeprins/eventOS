import { ref, shallowRef } from 'vue'
import type { ApiClient, Query } from './http'
import type { Paginated } from './types'

/** Cursor-paginated list with "load more" (the API never uses offset pagination). */
export function useCursorList<T>(api: ApiClient, path: () => string, query: () => Query = () => ({})) {
  const items = shallowRef<T[]>([])
  const nextCursor = ref<string | null>(null)
  const loading = ref(false)
  const error = ref<unknown>(null)
  let generation = 0

  async function fetchPage(reset: boolean): Promise<void> {
    const current = ++generation
    loading.value = true
    error.value = null
    try {
      const page = await api.get<Paginated<T>>(path(), { ...query(), cursor: reset ? undefined : nextCursor.value })
      if (current !== generation) return
      items.value = reset ? page.data : [...items.value, ...page.data]
      nextCursor.value = page.meta?.next_cursor ?? null
    } catch (e) {
      if (current === generation) error.value = e
    } finally {
      if (current === generation) loading.value = false
    }
  }

  return {
    items,
    loading,
    error,
    hasMore: () => nextCursor.value !== null,
    reload: () => fetchPage(true),
    loadMore: () => fetchPage(false),
  }
}
