import { expect, test, type Page } from '@playwright/test'
import { authFile, field, openPortal, portalPageAs } from './helpers'

/** Calls the API from the page with the session cookie; returns status and parsed body. */
async function api(page: Page, method: string, path: string, body?: unknown): Promise<{ status: number; code?: string }> {
  return page.evaluate(async ({ method, path, body }) => {
    const xsrf = decodeURIComponent(document.cookie.split('; ').find((c) => c.startsWith('XSRF-TOKEN='))?.split('=')[1] ?? '')
    const response = await fetch(`/api/v1${path}`, {
      method,
      credentials: 'include',
      headers: { Accept: 'application/json', 'Content-Type': 'application/json', 'X-XSRF-TOKEN': xsrf },
      body: body === undefined ? undefined : JSON.stringify(body),
    })
    const json = await response.json().catch(() => ({}))
    return { status: response.status, code: json.code }
  }, { method, path, body })
}

/** Removes domains left behind by earlier (interrupted) e2e runs. */
async function removeE2eDomains(page: Page, org: string): Promise<void> {
  await page.evaluate(async (org) => {
    const xsrf = decodeURIComponent(document.cookie.split('; ').find((c) => c.startsWith('XSRF-TOKEN='))?.split('=')[1] ?? '')
    const headers = { Accept: 'application/json', 'X-XSRF-TOKEN': xsrf }
    const list = await (await fetch(`/api/v1/organizations/${org}/domains`, { headers, credentials: 'include' })).json()
    for (const d of list.data as { id: string; hostname: string }[]) {
      if (d.hostname.endsWith('.e2e-zomerklanken.be')) {
        await fetch(`/api/v1/organizations/${org}/domains/${d.id}`, { method: 'DELETE', headers, credentials: 'include' })
      }
    }
  }, org)
}

test.describe('Zomerklanken (Pro: white-label, no own app)', () => {
  test.use({ storageState: authFile('zomerklankenAdmin') })

  test('the subscription page shows the plan, limits and modules', async ({ page }) => {
    await openPortal(page)
    await page.getByRole('navigation').getByRole('link', { name: 'Abonnement' }).click()
    await expect(page.getByRole('heading', { name: 'Abonnement' })).toBeVisible()
    await expect(page.getByText('Pro', { exact: true }).first()).toBeVisible()
    await expect(page.getByText('Limieten')).toBeVisible()
    await expect(page.getByText('Eigen app').first()).toBeVisible()
    // Modules outside the plan are not offered in the navigation.
    await expect(page.getByRole('navigation').getByRole('link', { name: 'Domeinnamen' })).toBeVisible()
    await expect(page.getByRole('navigation').getByRole('link', { name: 'Eigen app' })).toHaveCount(0)
  })

  test('a domain is added, shows its DNS records, fails verification and is removed', async ({ page }) => {
    const org = await openPortal(page)
    // Leftovers of an interrupted run would count against the limit of 5 domains.
    await removeE2eDomains(page, org)
    const hostname = `portaal-${Date.now().toString(36)}.e2e-zomerklanken.be`
    await page.goto(`/o/${org}/domains`)
    await page.getByRole('button', { name: 'Domeinnaam toevoegen' }).click()
    const dialog = page.getByRole('dialog')
    await dialog.getByLabel(field('Domeinnaam')).fill(hostname)
    await dialog.getByRole('button', { name: 'Toevoegen' }).click()

    try {
      await expect(page.getByText(hostname, { exact: true }).first()).toBeVisible()
      await expect(page.getByText(`_eventos-challenge.${hostname}`)).toBeVisible()

      // No TXT record exists for this name: the claim stays unverified, with the reason.
      await page.getByRole('button', { name: 'Nu verifiëren' }).first().click()
      await expect(page.getByRole('alert').getByText(/TXT-record .* niet gevonden/).first()).toBeVisible({ timeout: 15_000 })

      await page.getByRole('button', { name: `${hostname} verwijderen` }).click()
      await page.getByRole('dialog').getByRole('button', { name: 'Verwijderen' }).click()
      await expect(page.getByText('Domeinnaam verwijderd.')).toBeVisible()
      await expect(page.getByText(hostname, { exact: true })).toHaveCount(0)
    } finally {
      await removeE2eDomains(page, org)
    }
  })

  test('platform hostnames and IP addresses cannot be claimed', async ({ page }) => {
    const org = await openPortal(page)
    for (const hostname of ['portaal.eventos.app', '10.0.0.1']) {
      const response = await api(page, 'POST', `/organizations/${org}/domains`, { hostname, purpose: 'portal' })
      expect(response.status, hostname).toBe(422)
    }
  })

  test('the own-app module is refused by the API when it is not in the plan', async ({ page }) => {
    const org = await openPortal(page)
    const response = await api(page, 'POST', `/organizations/${org}/apps`, { app_name: 'Zomerklanken' })
    expect(response).toEqual({ status: 403, code: 'module_not_in_plan' })
  })
})

test('tenant boundary: another organizer can neither see nor change Zomerklanken white-label data', async ({ browser }) => {
  const owner = await portalPageAs(browser, 'zomerklankenAdmin')
  const zomerklanken = await openPortal(owner)
  const hostname = `grens-${Date.now().toString(36)}.e2e-zomerklanken.be`
  const created = await owner.evaluate(async ({ org, hostname }) => {
    const xsrf = decodeURIComponent(document.cookie.split('; ').find((c) => c.startsWith('XSRF-TOKEN='))?.split('=')[1] ?? '')
    const response = await fetch(`/api/v1/organizations/${org}/domains`, {
      method: 'POST', credentials: 'include',
      headers: { Accept: 'application/json', 'Content-Type': 'application/json', 'X-XSRF-TOKEN': xsrf },
      body: JSON.stringify({ hostname, purpose: 'portal' }),
    })
    return (await response.json()).data.id as string
  }, { org: zomerklanken, hostname })

  try {
    const other = await portalPageAs(browser, 'stadsfeestenAdmin')
    await openPortal(other)
    const results = {
      branding: (await api(other, 'GET', `/organizations/${zomerklanken}/branding`)).status,
      brandingWrite: (await api(other, 'PATCH', `/organizations/${zomerklanken}/branding`, { primary_color: '#000000' })).status,
      domains: (await api(other, 'GET', `/organizations/${zomerklanken}/domains`)).status,
      verify: (await api(other, 'POST', `/organizations/${zomerklanken}/domains/${created}/verify`)).status,
      remove: (await api(other, 'DELETE', `/organizations/${zomerklanken}/domains/${created}`)).status,
      apps: (await api(other, 'GET', `/organizations/${zomerklanken}/apps`)).status,
      subscription: (await api(other, 'GET', `/organizations/${zomerklanken}/subscription`)).status,
    }
    expect(results).toEqual({ branding: 404, brandingWrite: 404, domains: 404, verify: 404, remove: 404, apps: 404, subscription: 404 })

    // Stadsfeesten (Starter) has no white-label: no menu item, and its own API refuses.
    await expect(other.getByRole('navigation').getByRole('link', { name: 'Domeinnamen' })).toHaveCount(0)
    // The other organizer's DELETE changed nothing: the owner still has the domain.
    expect((await api(owner, 'GET', `/organizations/${zomerklanken}/domains`)).status).toBe(200)
    await owner.goto(`/o/${zomerklanken}/domains`)
    await expect(owner.getByText(hostname, { exact: true }).first()).toBeVisible()
  } finally {
    await api(owner, 'DELETE', `/organizations/${zomerklanken}/domains/${created}`)
  }
})
