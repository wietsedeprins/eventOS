import { beforeEach, describe, expect, it, vi } from 'vitest'
import { createApiClient } from '../src/http'
import { ApiError, errorMessage } from '../src/errors'

function json(status: number, body: unknown, type = 'application/json'): Response {
  return new Response(body === null ? null : JSON.stringify(body), { status, headers: { 'Content-Type': type } })
}

describe('api client', () => {
  beforeEach(() => {
    document.cookie = 'XSRF-TOKEN=; expires=Thu, 01 Jan 1970 00:00:00 GMT'
  })

  it('fetches the CSRF cookie before the first state-changing request and sends it back', async () => {
    const calls: [string, RequestInit][] = []
    const fetch = vi.fn(async (url: string, init: RequestInit = {}) => {
      calls.push([url, init])
      if (url === '/sanctum/csrf-cookie') {
        document.cookie = 'XSRF-TOKEN=abc%3D%3D'
        return new Response(null, { status: 204 })
      }
      return json(200, { data: { ok: true } })
    })
    const api = createApiClient({ fetch: fetch as unknown as typeof globalThis.fetch })

    await api.post('/auth/login', { email: 'a@example.com' })

    expect(calls.map((c) => c[0])).toEqual(['/sanctum/csrf-cookie', '/api/v1/auth/login'])
    const headers = calls[1]![1].headers as Record<string, string>
    expect(headers['X-XSRF-TOKEN']).toBe('abc==')
    expect(calls[1]![1].credentials).toBe('include')
  })

  it('does not send the CSRF header on GET requests and serializes queries', async () => {
    document.cookie = 'XSRF-TOKEN=abc'
    const fetch = vi.fn(async () => json(200, { data: [] }))
    const api = createApiClient({ fetch: fetch as unknown as typeof globalThis.fetch })

    await api.get('/events', { status: 'draft', include_archived: true, search: '', cursor: null })

    const [url, init] = fetch.mock.calls[0] as unknown as [string, RequestInit]
    expect(url).toBe('/api/v1/events?status=draft&include_archived=1')
    expect((init.headers as Record<string, string>)['X-XSRF-TOKEN']).toBeUndefined()
  })

  it('turns problem documents into ApiError with code and field errors', async () => {
    document.cookie = 'XSRF-TOKEN=abc'
    const fetch = vi.fn(async () =>
      json(422, { title: 'Validatie mislukt', code: 'validation_failed', errors: { name: ['Naam is verplicht.'] } }, 'application/problem+json'),
    )
    const api = createApiClient({ fetch: fetch as unknown as typeof globalThis.fetch })

    const error = await api.post('/events', {}).catch((e: unknown) => e)
    expect(error).toBeInstanceOf(ApiError)
    expect((error as ApiError).code).toBe('validation_failed')
    expect((error as ApiError).field('name')).toBe('Naam is verplicht.')
    expect((error as ApiError).isValidation).toBe(true)
  })

  it('retries once after a CSRF mismatch (419)', async () => {
    document.cookie = 'XSRF-TOKEN=old'
    let attempts = 0
    const fetch = vi.fn(async (url: string) => {
      if (url === '/sanctum/csrf-cookie') {
        document.cookie = 'XSRF-TOKEN=new'
        return new Response(null, { status: 204 })
      }
      attempts++
      return attempts === 1 ? json(419, { code: 'csrf_token_mismatch' }) : new Response(null, { status: 204 })
    })
    const api = createApiClient({ fetch: fetch as unknown as typeof globalThis.fetch })

    await expect(api.delete('/x')).resolves.toBeUndefined()
    expect(attempts).toBe(2)
  })

  it('reports 401 and network failures', async () => {
    const onUnauthenticated = vi.fn()
    const api = createApiClient({ fetch: (async () => json(401, { code: 'unauthenticated' })) as typeof globalThis.fetch, onUnauthenticated })
    await expect(api.get('/me')).rejects.toMatchObject({ status: 401 })
    expect(onUnauthenticated).toHaveBeenCalledOnce()

    const offline = createApiClient({ fetch: (async () => { throw new TypeError('Failed to fetch') }) as typeof globalThis.fetch })
    const error = await offline.get('/me').catch((e: unknown) => e)
    expect(errorMessage(error)).toContain('Geen verbinding')
  })
})
