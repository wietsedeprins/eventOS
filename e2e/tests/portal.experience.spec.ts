import { expect, test, type Page } from '@playwright/test'
import { authFile, openPortal, portalPageAs, unique } from './helpers'

test.use({ storageState: authFile('zomerklankenAdmin') })

async function openFestival(page: Page): Promise<void> {
  const org = await openPortal(page)
  await page.goto(`/o/${org}/events`)
  await page.getByText('Zomerklanken Festival 2027').click()
}

test('the program shows the day schedule per festival day', async ({ page }) => {
  await openFestival(page)
  await page.getByRole('link', { name: 'Programma' }).click()
  await expect(page.getByRole('heading', { name: 'Podia' })).toBeVisible()
  await expect(page.getByText('Hoofdpodium').first()).toBeVisible()
  await expect(page.getByRole('heading', { name: /vrijdag 9 juli/i })).toBeVisible()
  await expect(page.getByRole('heading', { name: /zondag 11 juli/i })).toBeVisible()
})

test('an FAQ item is added in two languages and removed again', async ({ page }) => {
  await openFestival(page)
  await page.getByRole('link', { name: 'Info & FAQ' }).click()
  const question = unique('Mag mijn hond mee?')
  await page.getByRole('button', { name: 'Vraag', exact: true }).click()
  const dialog = page.getByRole('dialog')
  await dialog.getByLabel(/^Vraag/).fill(question)
  await dialog.getByLabel(/^Antwoord/).fill('Enkel assistentiehonden.')
  await dialog.getByRole('tab', { name: /^en/ }).first().click()
  await dialog.getByRole('button', { name: 'Opslaan' }).click()
  await expect(page.getByText('Vraag opgeslagen.')).toBeVisible()
  await expect(page.getByText(question)).toBeVisible()

  const row = page.getByRole('listitem').filter({ hasText: question })
  await row.getByRole('button', { name: 'Vraag verwijderen' }).click()
  await page.getByRole('dialog').getByRole('button', { name: 'Verwijderen' }).click()
  await expect(page.getByText(question)).toHaveCount(0)
})

test('the default language is required for translated texts', async ({ page }) => {
  await openFestival(page)
  await page.getByRole('link', { name: 'Nieuws & push' }).click()
  await page.getByRole('button', { name: 'Bericht', exact: true }).click()
  const dialog = page.getByRole('dialog')
  await dialog.getByRole('radio', { name: 'Concept bewaren' }).check()
  await dialog.getByRole('button', { name: 'Opslaan' }).click()
  await expect(dialog.getByRole('alert').first()).toBeVisible()
})

test('staff can read the visitor app content but not change it', async ({ browser }) => {
  const page = await portalPageAs(browser, 'zomerklankenStaff')
  await page.goto('/')
  await page.getByText('Zomerklanken Festival 2027').first().click()
  await page.getByRole('link', { name: 'Programma' }).click()
  await expect(page.getByText('Hoofdpodium').first()).toBeVisible()
  await expect(page.getByRole('button', { name: 'Optreden' })).toHaveCount(0)
  await page.getByRole('link', { name: 'App', exact: true }).click()
  await expect(page.getByText('Je kan deze instellingen bekijken, maar niet wijzigen.')).toBeVisible()
  await page.context().close()
})
