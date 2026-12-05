import { ref, shallowRef } from 'vue'
import { ApiError, errorMessage } from '@eventos/web-core'

/**
 * Wraps an async action for forms: loading flag, field errors (422) and a general message.
 * Usage: const save = useAsync(() => api.patch(...)); await save.run()
 */
export function useAsync<A extends unknown[], R>(action: (...args: A) => Promise<R>) {
  const loading = ref(false)
  const error = shallowRef<ApiError | null>(null)
  const message = ref<string | null>(null)

  async function run(...args: A): Promise<R | undefined> {
    loading.value = true
    error.value = null
    message.value = null
    try {
      return await action(...args)
    } catch (e) {
      error.value = e instanceof ApiError ? e : null
      // Field errors are shown next to the fields; only other errors get a general message.
      message.value = e instanceof ApiError && e.isValidation ? null : errorMessage(e)
      return undefined
    } finally {
      loading.value = false
    }
  }

  return {
    loading,
    error,
    message,
    run,
    field: (name: string) => error.value?.field(name),
  }
}
