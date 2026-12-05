import { computed, ref } from 'vue'
import type { ApiClient } from './http'
import { ApiError } from './errors'
import type { AuthResult, Item, User } from './types'

/**
 * Authenticated-user state for an SPA. The session itself lives in an HttpOnly
 * cookie managed by the API; this store only mirrors who is signed in.
 */
export function createSession(api: ApiClient) {
  const user = ref<User | null>(null)
  const loaded = ref(false)
  let pending: Promise<User | null> | null = null

  async function load(force = false): Promise<User | null> {
    if (loaded.value && !force) return user.value
    pending ??= api
      .get<Item<User>>('/me')
      .then((response) => (user.value = response.data))
      .catch((error: unknown) => {
        if (error instanceof ApiError && error.status === 401) return (user.value = null)
        throw error
      })
      .finally(() => {
        loaded.value = true
        pending = null
      })
    return pending
  }

  async function login(email: string, password: string): Promise<User> {
    const response = await api.post<{ data: User; auth: AuthResult }>('/auth/login', { email, password })
    user.value = response.data
    loaded.value = true
    return response.data
  }

  async function register(payload: { name: string; email: string; password: string; password_confirmation: string }): Promise<User> {
    const response = await api.post<{ data: User; auth: AuthResult }>('/auth/register', payload)
    user.value = response.data
    loaded.value = true
    return response.data
  }

  async function logout(): Promise<void> {
    try {
      await api.post('/auth/logout')
    } finally {
      clear()
    }
  }

  function clear(): void {
    user.value = null
    loaded.value = true
  }

  function setUser(next: User): void {
    user.value = next
    loaded.value = true
  }

  return {
    user,
    loaded,
    isAuthenticated: computed(() => user.value !== null),
    load,
    login,
    register,
    logout,
    clear,
    setUser,
  }
}

export type Session = ReturnType<typeof createSession>
