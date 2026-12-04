import type { InjectionKey, Ref } from 'vue'
import type { EventSummary } from '@eventos/web-core'

export interface EventContext {
  event: Ref<EventSummary | null>
  reload: () => Promise<void>
  replace: (event: EventSummary) => void
}

export const eventContextKey: InjectionKey<EventContext> = Symbol('event')
