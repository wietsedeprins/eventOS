import { expect, test } from '@playwright/test'
import { accounts, authFile, field, login, unique } from './helpers'

test('an organizer account cannot use the platform console', async ({ page }) => {
  await login(page, accounts.stadsfeestenAdmin)
  await expect(page.getByText('Dit account is geen platformbeheerder')).toBeVisible()
  await page.goto('/organizations')
  await expect(page).toHaveURL(/\/login/)
})

test.describe('as an organizer', () => {
  test.use({ storageState: authFile('zomerklankenAdmin') })

  test('the console sends an organizer away and the admin API answers 404', async ({ page }) => {
    await page.goto('/organizations')
    await expect(page.getByText('Dit is de platformconsole')).toBeVisible()
    const statuses = await page.evaluate(async () => {
      const xsrf = decodeURIComponent(document.cookie.split('; ').find((c) => c.startsWith('XSRF-TOKEN='))?.split('=')[1] ?? '')
      const headers = { Accept: 'application/json', 'Content-Type': 'application/json', 'X-XSRF-TOKEN': xsrf }
      const me = (await fetch('/api/v1/me', { headers, credentials: 'include' })).status
      const list = (await fetch('/api/v1/admin/organizations', { headers, credentials: 'include' })).status
      const settings = (await fetch('/api/v1/admin/settings', { method: 'PATCH', headers, credentials: 'include', body: JSON.stringify({ allow_registration: false }) })).status
      return { me, list, settings }
    })
    expect(statuses).toEqual({ me: 200, list: 404, settings: 404 })
  })
})

test.describe('as the platform admin', () => {
  test.use({ storageState: authFile('platformAdmin') })

  test('the platform admin sees statistics and all organizations', async ({ page }) => {
    await page.goto('/')
    await expect(page.getByRole('heading', { name: 'Platformoverzicht' })).toBeVisible()
    await expect(page.getByText('Maandelijkse omzet (MRR)')).toBeVisible()
    await page.getByRole('navigation').getByRole('link', { name: 'Organisaties' }).click()
    await expect(page).toHaveURL(/\/organizations$/)
    const organizations = page.getByRole('table')
    await expect(organizations.getByText('Zomerklanken vzw')).toBeVisible()
    await expect(organizations.getByText('Stadsfeesten Noord')).toBeVisible()
    await page.getByRole('navigation').getByRole('link', { name: 'Evenementen' }).click()
    await expect(page).toHaveURL(/\/events$/)
    await expect(page.getByRole('table').getByText('Zomerklanken Festival 2027')).toBeVisible()
  })

  test('the platform admin creates, activates and suspends an organization', async ({ page }) => {
    const name = unique('E2E Organisatie')
    await page.goto('/organizations')
    await page.getByRole('button', { name: 'Nieuwe organisatie' }).click()
    const dialog = page.getByRole('dialog')
    await dialog.getByLabel(field('Naam')).fill(name)
    await dialog.getByLabel(field('E-mailadres eigenaar')).fill(`eigenaar+${Date.now()}@example.com`)
    await dialog.getByRole('button', { name: 'Aanmaken en uitnodigen' }).click()

    await expect(page.getByRole('heading', { name })).toBeVisible()
    await expect(page.getByText('In afwachting').first()).toBeVisible()

    await page.getByRole('button', { name: 'Activeren' }).click()
    await page.getByRole('dialog').getByRole('button', { name: 'Activeren' }).click()
    await expect(page.getByText('Actief', { exact: true }).first()).toBeVisible()

    // Suspending requires a reason.
    await page.getByRole('button', { name: 'Opschorten' }).click()
    const confirm = page.getByRole('dialog')
    await expect(confirm.getByRole('button', { name: 'Opschorten' })).toBeDisabled()
    await confirm.getByRole('textbox').fill('E2E: wanbetaling')
    await confirm.getByRole('button', { name: 'Opschorten' }).click()
    await expect(page.getByText('Reden: E2E: wanbetaling')).toBeVisible()

    // Every step is in the audit log of the organization.
    await page.getByRole('link', { name: 'Volledige auditlog' }).click()
    await expect(page.getByRole('table').getByText('Status organisatie gewijzigd')).toHaveCount(2)
    await expect(page.getByRole('table').getByText('Organisatie aangemaakt')).toBeVisible()
  })

  test('the platform admin cannot deactivate their own account', async ({ page }) => {
    await page.goto('/users')
    // The table, not the account menu in the sidebar, which shows the same address.
    await page.getByRole('table').getByText(accounts.platformAdmin).click()
    await expect(page).toHaveURL(/\/users\/[0-9a-f-]{36}$/)
    await expect(page.getByText('Je kan jezelf niet deactiveren.')).toBeVisible()
    await expect(page.getByRole('button', { name: 'Deactiveren' })).toHaveCount(0)
  })

  test('platform settings are saved', async ({ page }) => {
    await page.goto('/settings')
    const announcement = page.getByLabel(field('Tekst'))
    const original = await announcement.inputValue()
    try {
      await announcement.fill('E2E: gepland onderhoud')
      await page.getByRole('button', { name: 'Instellingen bewaren' }).click()
      await expect(page.getByText('Platforminstellingen bewaard.')).toBeVisible()
      await page.reload()
      await expect(page.getByLabel(field('Tekst'))).toHaveValue('E2E: gepland onderhoud')
    } finally {
      await page.getByLabel(field('Tekst')).fill(original)
      await page.getByRole('button', { name: 'Instellingen bewaren' }).click()
      await expect(page.getByText('Platforminstellingen bewaard.').first()).toBeVisible()
    }
  })
})
