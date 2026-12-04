import { mkdirSync } from 'node:fs'
import { chromium } from '@playwright/test'
import { accounts, authFile, DEMO_PASSWORD, type Account } from './tests/accounts'

/**
 * Signs every demo account in once and stores its session cookie. Tests reuse these sessions
 * instead of logging in again and again: the API allows only 5 login attempts per minute
 * per account and IP address (that limit stays on in tests).
 */
export default async function globalSetup(): Promise<void> {
  const backend = process.env.EVENTOS_API_URL ?? 'http://127.0.0.1:8000'
  try {
    const response = await fetch(`${backend}/api/v1/platform`, { headers: { Accept: 'application/json' } })
    if (!response.ok) throw new Error(`status ${response.status}`)
  } catch (e) {
    throw new Error(`Backend not reachable on ${backend} (${String(e)}). Start it with "php artisan serve" in apps/backend.`)
  }

  mkdirSync('.auth', { recursive: true })
  const browser = await chromium.launch(process.env.PW_CHROMIUM_PATH ? { executablePath: process.env.PW_CHROMIUM_PATH } : {})
  try {
    for (const account of Object.keys(accounts) as Account[]) {
      const context = await browser.newContext({ baseURL: 'http://127.0.0.1:5173' })
      const page = await context.newPage()
      await page.goto('/login')
      const status = await page.evaluate(async ({ email, password }) => {
        await fetch('/sanctum/csrf-cookie', { credentials: 'include' })
        const xsrf = decodeURIComponent(document.cookie.split('; ').find((c) => c.startsWith('XSRF-TOKEN='))?.split('=')[1] ?? '')
        const response = await fetch('/api/v1/auth/login', {
          method: 'POST',
          credentials: 'include',
          headers: { Accept: 'application/json', 'Content-Type': 'application/json', 'X-XSRF-TOKEN': xsrf },
          body: JSON.stringify({ email, password }),
        })
        return response.status
      }, { email: accounts[account], password: DEMO_PASSWORD })
      if (status !== 200) {
        throw new Error(`Login for ${accounts[account]} failed with ${status}. Run "php artisan eventos:demo" (or wait a minute after a 429).`)
      }
      await context.storageState({ path: authFile(account) })
      await context.close()
    }
  } finally {
    await browser.close()
  }
}
