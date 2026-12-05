import { ref } from 'vue'

export interface ConfirmOptions {
  title: string
  message: string
  confirmLabel?: string
  tone?: 'danger' | 'primary'
  /** Ask for a free-text reason (e.g. suspending an organization). */
  reason?: { label: string; required: boolean }
}

interface PendingConfirm extends ConfirmOptions {
  resolve: (result: { confirmed: boolean; reason: string }) => void
}

const pending = ref<PendingConfirm | null>(null)

/** Promise-based confirmation dialog (rendered by <UiConfirmHost />). */
export function useConfirm() {
  function confirm(options: ConfirmOptions): Promise<{ confirmed: boolean; reason: string }> {
    return new Promise((resolve) => {
      pending.value = { ...options, resolve }
    })
  }

  function settle(confirmed: boolean, reason = ''): void {
    pending.value?.resolve({ confirmed, reason })
    pending.value = null
  }

  return { pending, confirm, settle }
}
