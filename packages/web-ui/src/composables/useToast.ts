import { readonly, ref } from 'vue'

export interface Toast {
  id: number
  message: string
  tone: 'success' | 'error' | 'info'
}

const toasts = ref<Toast[]>([])
let next = 0

function dismiss(id: number): void {
  toasts.value = toasts.value.filter((t) => t.id !== id)
}

function push(message: string, tone: Toast['tone'] = 'success', timeout = 4500): void {
  const id = ++next
  toasts.value = [...toasts.value, { id, message, tone }]
  if (timeout > 0) setTimeout(() => dismiss(id), timeout)
}

/** Global, app-wide notifications (rendered by <UiToaster />). */
export function useToast() {
  return {
    toasts: readonly(toasts),
    success: (message: string) => push(message, 'success'),
    error: (message: string) => push(message, 'error', 7000),
    info: (message: string) => push(message, 'info'),
    dismiss,
  }
}
