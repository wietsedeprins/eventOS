import { ApiError, type ProblemDocument } from './errors'

export interface ApiClientOptions {
  /** Base URL of the versioned API. Same-origin in all environments (reverse proxy / Vite proxy). */
  baseUrl?: string
  /** Sanctum endpoint that sets the XSRF-TOKEN cookie. */
  csrfUrl?: string
  /** Called once per 401, e.g. to send the user to the login page. */
  onUnauthenticated?: () => void
  fetch?: typeof fetch
}

export type Query = Record<string, string | number | boolean | null | undefined>

export interface RequestOptions {
  query?: Query
  body?: unknown
  signal?: AbortSignal
}

const SAFE_METHODS = new Set(['GET', 'HEAD', 'OPTIONS'])

export function readCookie(name: string): string | null {
  if (typeof document === 'undefined') return null
  const match = document.cookie.split('; ').find((row) => row.startsWith(`${name}=`))
  return match ? decodeURIComponent(match.slice(name.length + 1)) : null
}

export function buildQuery(query: Query = {}): string {
  const params = new URLSearchParams()
  for (const [key, value] of Object.entries(query)) {
    if (value === undefined || value === null || value === '') continue
    params.set(key, typeof value === 'boolean' ? (value ? '1' : '0') : String(value))
  }
  const text = params.toString()
  return text ? `?${text}` : ''
}

/**
 * Thin fetch wrapper for the EventOS API.
 *
 * The SPAs authenticate with Sanctum's session cookie: requests include credentials,
 * and every state-changing request carries the X-XSRF-TOKEN header. No token is ever
 * stored in localStorage.
 */
export function createApiClient(options: ApiClientOptions = {}) {
  const baseUrl = options.baseUrl ?? '/api/v1'
  const csrfUrl = options.csrfUrl ?? '/sanctum/csrf-cookie'
  const doFetch = options.fetch ?? ((...args: Parameters<typeof fetch>) => fetch(...args))
  let csrfPromise: Promise<void> | null = null

  async function ensureCsrf(force = false): Promise<void> {
    if (!force && readCookie('XSRF-TOKEN')) return
    csrfPromise ??= doFetch(csrfUrl, { credentials: 'include', headers: { Accept: 'application/json' } })
      .then(() => undefined)
      .finally(() => {
        csrfPromise = null
      })
    await csrfPromise
  }

  async function request<T>(method: string, path: string, opts: RequestOptions = {}, retried = false): Promise<T> {
    const unsafe = !SAFE_METHODS.has(method)
    if (unsafe) await ensureCsrf()

    const headers: Record<string, string> = {
      Accept: 'application/json',
      'X-Requested-With': 'XMLHttpRequest',
    }
    const xsrf = readCookie('XSRF-TOKEN')
    if (unsafe && xsrf) headers['X-XSRF-TOKEN'] = xsrf

    let body: BodyInit | undefined
    if (opts.body instanceof FormData) {
      body = opts.body
    } else if (opts.body !== undefined) {
      headers['Content-Type'] = 'application/json'
      body = JSON.stringify(opts.body)
    }

    let response: Response
    try {
      response = await doFetch(`${baseUrl}${path}${buildQuery(opts.query)}`, {
        method,
        headers,
        body,
        credentials: 'include',
        signal: opts.signal,
      })
    } catch (error) {
      if (error instanceof DOMException && error.name === 'AbortError') throw error
      throw new ApiError(0, { title: 'Network error' })
    }

    // CSRF token expired (e.g. session rotated): fetch a new one and retry once.
    if (response.status === 419 && !retried) {
      await ensureCsrf(true)
      return request<T>(method, path, opts, true)
    }

    if (response.status === 204) return undefined as T

    const isJson = (response.headers.get('Content-Type') ?? '').includes('json')
    const payload: unknown = isJson ? await response.json() : null

    if (!response.ok) {
      if (response.status === 401) options.onUnauthenticated?.()
      throw new ApiError(response.status, (payload ?? {}) as ProblemDocument)
    }

    return payload as T
  }

  return {
    ensureCsrf,
    get: <T>(path: string, query?: Query, signal?: AbortSignal) => request<T>('GET', path, { query, signal }),
    post: <T>(path: string, body?: unknown) => request<T>('POST', path, { body }),
    patch: <T>(path: string, body?: unknown) => request<T>('PATCH', path, { body }),
    put: <T>(path: string, body?: unknown) => request<T>('PUT', path, { body }),
    delete: <T = void>(path: string) => request<T>('DELETE', path),
  }
}

export type ApiClient = ReturnType<typeof createApiClient>
