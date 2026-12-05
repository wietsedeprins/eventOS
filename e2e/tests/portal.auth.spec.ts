import { expect, test } from '@playwright/test'
import { accounts, authFile, field, login, openPortal } from './helpers'

test('an organizer signs in through the form and lands on the dashboard', async ({ page }) => {
  await login(page, accounts.zomerklankenAdmin)
  await expect(page).toHaveURL(/\/o\/[0-9a-f-]{36}/)
  await expect(page.getByRole('heading', { name: 'Welkom, Sara' })).toBeVisible()
  await expect(page.getByText('Zomerklanken vzw').first()).toBeVisible()
  await expect(page.getByText('Zomerklanken Festival 2027').first()).toBeVisible()
})

test('a wrong password shows an error and stays on the login page', async ({ page }) => {
  await login(page, accounts.zomerklankenManager, 'niet-het-wachtwoord')
  await expect(page.getByRole('alert').first()).toBeVisible()
  await expect(page).toHaveURL(/\/login/)
})

test('pages that need a session redirect to the login page and back', async ({ page }) => {
  await page.goto('/organizations')
  await expect(page).toHaveURL(/\/login\?redirect=/)
  await page.getByLabel(field('E-mailadres')).fill(accounts.zomerklankenManager)
  await page.getByLabel(field('Wachtwoord')).fill('EventOS-demo-2027')
  await page.getByRole('button', { name: 'Aanmelden' }).click()
  await expect(page).toHaveURL(/\/organizations$/)
})

test.describe('with a session', () => {
  test.use({ storageState: authFile('zomerklankenManager') })

  test('the event manager sees the organization but not its settings pages', async ({ page }) => {
    await openPortal(page)
    await expect(page.getByRole('link', { name: 'Medewerkers', exact: true })).toBeVisible()
    await expect(page.getByRole('link', { name: 'Activiteit' })).toHaveCount(0)
  })
})

test('signing out ends the session', async ({ page }) => {
  await login(page, accounts.zomerklankenManager)
  await expect(page).toHaveURL(/\/o\//)
  await page.getByRole('button', { name: /Jonas Maes/ }).click()
  await page.getByRole('menuitem', { name: 'Afmelden' }).click()
  await expect(page).toHaveURL(/\/login/)
  await page.goto('/')
  await expect(page).toHaveURL(/\/login/)
})
