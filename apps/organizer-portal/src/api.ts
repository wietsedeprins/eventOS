import { createApiClient, createSession } from '@eventos/web-core'
import { router } from './router'

export const api = createApiClient({
  onUnauthenticated: () => {
    session.clear()
    const current = router.currentRoute.value
    if (!current.meta.public) {
      void router.push({ name: 'login', query: { redirect: current.fullPath } })
    }
  },
})

export const session = createSession(api)
