import { defineConfig, devices } from '@playwright/test'

/**
 * Runs against the demo data (`php artisan eventos:demo`) on a running backend.
 * The two SPAs are started by Playwright unless they already run.
 *
 *   EVENTOS_API_URL     backend base URL, default http://127.0.0.1:8000
 *   PW_CHROMIUM_PATH    optional Chromium binary (e.g. a pre-installed one)
 */
const backend = process.env.EVENTOS_API_URL ?? 'http://127.0.0.1:8000'

export default defineConfig({
  testDir: './tests',
  fullyParallel: false,
  workers: 1,
  timeout: 30_000,
  expect: { timeout: 8_000 },
  retries: process.env.CI ? 1 : 0,
  reporter: process.env.CI ? [['list'], ['html', { open: 'never' }]] : 'list',
  globalSetup: './global-setup.ts',
  use: {
    locale: 'nl-BE',
    timezoneId: 'Europe/Brussels',
    screenshot: 'only-on-failure',
    launchOptions: process.env.PW_CHROMIUM_PATH ? { executablePath: process.env.PW_CHROMIUM_PATH } : {},
  },
  projects: [
    { name: 'portal', testMatch: /portal\..*\.spec\.ts/, use: { ...devices['Desktop Chrome'], baseURL: 'http://127.0.0.1:5173' } },
    { name: 'admin', testMatch: /admin\..*\.spec\.ts/, use: { ...devices['Desktop Chrome'], baseURL: 'http://127.0.0.1:5174' } },
  ],
  webServer: [
    {
      command: 'pnpm --filter @eventos/organizer-portal exec vite --host 127.0.0.1',
      url: 'http://127.0.0.1:5173',
      reuseExistingServer: true,
      env: { EVENTOS_API_URL: backend },
    },
    {
      command: 'pnpm --filter @eventos/platform-admin exec vite --host 127.0.0.1',
      url: 'http://127.0.0.1:5174',
      reuseExistingServer: true,
      env: { EVENTOS_API_URL: backend },
    },
  ],
})
