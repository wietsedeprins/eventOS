import { expect, test } from '@playwright/test'
import { authFile, openPortal, portalPageAs } from './helpers'

/** SECURITY: an organizer never sees or changes data of another organization. */
test.describe('tenant isolation', () => {
  let zomerklanken: string

  test.use({ storageState: authFile('stadsfeestenAdmin') })

  test.beforeAll(async ({ browser }) => {
    const page = await portalPageAs(browser, 'zomerklankenAdmin')
    zomerklanken = await openPortal(page)
    await page.context().close()
  })

  test('another organization only sees its own organization', async ({ page }) => {
    await openPortal(page)
    await page.goto('/organizations')
    await expect(page.getByText('Stadsfeesten Noord').first()).toBeVisible()
    await expect(page.getByText('Zomerklanken')).toHaveCount(0)
  })

  for (const path of ['', '/events', '/team', '/branding', '/settings', '/activity']) {
    test(`opening ${path || 'the dashboard'} of another organization gives "not found"`, async ({ page }) => {
      await openPortal(page)
      await page.goto(`/o/${zomerklanken}${path}`)
      await expect(page.getByRole('heading', { name: 'Pagina niet gevonden' })).toBeVisible()
      await expect(page.getByText('Zomerklanken Festival')).toHaveCount(0)
    })
  }

  test('the API refuses reads and writes on another organization with 404', async ({ page }) => {
    await openPortal(page)
    const results = await page.evaluate(async (org) => {
      const xsrf = decodeURIComponent(document.cookie.split('; ').find((c) => c.startsWith('XSRF-TOKEN='))?.split('=')[1] ?? '')
      const headers = { Accept: 'application/json', 'Content-Type': 'application/json', 'X-XSRF-TOKEN': xsrf }
      const call = async (method: string, path: string, body?: unknown) =>
        (await fetch(`/api/v1/organizations/${org}${path}`, { method, headers, credentials: 'include', body: body ? JSON.stringify(body) : undefined })).status
      return {
        dashboard: await call('GET', '/dashboard'),
        events: await call('GET', '/events'),
        branding: await call('PATCH', '/branding', { primary_color: '#000000' }),
        createEvent: await call('POST', '/events', { name: 'Kaping', starts_at: '2027-08-01T10:00:00Z', ends_at: '2027-08-01T20:00:00Z' }),
      }
    }, zomerklanken)
    expect(results).toEqual({ dashboard: 404, events: 404, branding: 404, createEvent: 404 })
  })
})

test('staff only see what their role allows', async ({ browser }) => {
  const page = await portalPageAs(browser, 'zomerklankenStaff')
  const org = await openPortal(page)
  await expect(page.getByRole('link', { name: 'Nieuw evenement' })).toHaveCount(0)
  await expect(page.getByRole('link', { name: 'Medewerkers' })).toHaveCount(0)
  await page.goto(`/o/${org}/team`)
  await expect(page.getByText('Geen toegang', { exact: true }).first()).toBeVisible()
})
