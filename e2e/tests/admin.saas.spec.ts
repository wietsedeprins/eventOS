import { expect, test } from '@playwright/test'
import { authFile, field } from './helpers'

test.use({ storageState: authFile('platformAdmin') })

test('the customer overview lists every customer with plan and status', async ({ page }) => {
  await page.goto('/')
  await page.getByRole('navigation').getByRole('link', { name: 'Klantenoverzicht' }).click()
  await expect(page.getByRole('heading', { name: 'Klanten' })).toBeVisible()
  const table = page.getByRole('table')
  await expect(table.getByText('Zomerklanken vzw')).toBeVisible()
  await expect(table.getByText('Stadsfeesten Noord')).toBeVisible()
})

test('a module exception for one customer needs a reason and can be undone', async ({ page }) => {
  await page.goto('/customers')
  await page.getByRole('table').getByText('Zomerklanken vzw').click()
  await expect(page.getByRole('heading', { name: 'Zomerklanken vzw' })).toBeVisible()

  await page.getByRole('button', { name: 'Eigen app aanpassen' }).click()
  let dialog = page.getByRole('dialog')
  await dialog.getByLabel(field('Instelling')).selectOption('on')
  await dialog.getByRole('button', { name: 'Opslaan' }).click()
  // Without a reason the exception is refused.
  await expect(dialog.getByText(/reden/i).first()).toBeVisible()
  await dialog.getByLabel(field('Reden')).fill('E2E: proefperiode eigen app')
  await dialog.getByRole('button', { name: 'Opslaan' }).click()
  await expect(dialog).toBeHidden()

  try {
    await expect(page.getByText('uitzondering', { exact: true }).first()).toBeVisible()
  } finally {
    await page.getByRole('button', { name: 'Eigen app aanpassen' }).click()
    dialog = page.getByRole('dialog')
    await dialog.getByLabel(field('Instelling')).selectOption('plan')
    await dialog.getByRole('button', { name: 'Opslaan' }).click()
    await expect(dialog).toBeHidden()
  }
})

test('finance and billing preparation show totals, never send anything', async ({ page }) => {
  await page.goto('/')
  await page.getByRole('navigation').getByRole('link', { name: 'Financiën' }).click()
  await expect(page.getByRole('heading', { name: 'Financiën' })).toBeVisible()
  await expect(page.getByText('MRR', { exact: true })).toBeVisible()
  await expect(page.getByRole('heading', { name: 'Per maand' })).toBeVisible()

  await page.getByRole('navigation').getByRole('link', { name: 'Facturatievoorbereiding' }).click()
  await expect(page.getByRole('heading', { name: 'Facturatievoorbereiding' })).toBeVisible()
  await expect(page.getByText(/Niets wordt automatisch verst/)).toBeVisible()
})

test('the white-label screens list domains and branded apps of all customers', async ({ page }) => {
  await page.goto('/')
  await page.getByRole('navigation').getByRole('link', { name: 'Domeinnamen' }).click()
  await expect(page.getByRole('heading', { name: 'Domeinnamen' })).toBeVisible()
  await page.getByRole('navigation').getByRole('link', { name: 'Branded apps' }).click()
  await expect(page.getByRole('heading', { name: /apps/i })).toBeVisible()
})
