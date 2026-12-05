import { expect, test } from '@playwright/test'
import { authFile, field, openPortal, portalPageAs } from './helpers'

test.use({ storageState: authFile('zomerklankenAdmin') })

test('an organization admin changes the brand colors and the portal follows', async ({ page }) => {
  const org = await openPortal(page)
  await page.goto(`/o/${org}/branding`)

  const primary = page.getByLabel(field('Primaire kleur'))
  const original = await primary.inputValue()
  const brand = () => page.evaluate(() => getComputedStyle(document.documentElement).getPropertyValue('--brand-primary').trim().toUpperCase())

  try {
    await primary.fill('#0F766E')
    await page.getByRole('button', { name: 'Branding opslaan' }).first().click()
    await expect(page.getByText('Branding opgeslagen.')).toBeVisible()
    await expect.poll(brand).toBe('#0F766E')

    // Persisted: still applied after a reload.
    await page.reload()
    await expect(page.getByLabel(field('Primaire kleur'))).toHaveValue('#0F766E')
    await expect.poll(brand).toBe('#0F766E')
  } finally {
    await page.getByLabel(field('Primaire kleur')).fill(original)
    await page.getByRole('button', { name: 'Branding opslaan' }).first().click()
    await expect(page.getByText('Branding opgeslagen.').first()).toBeVisible()
  }
})

test('invalid colors are refused', async ({ page }) => {
  const org = await openPortal(page)
  await page.goto(`/o/${org}/branding`)
  await page.getByLabel(field('Primaire kleur')).fill('rood')
  await page.getByRole('button', { name: 'Branding opslaan' }).first().click()
  await expect(page.getByRole('alert').first()).toBeVisible()
})

test('staff can view but not change the branding', async ({ browser }) => {
  const page = await portalPageAs(browser, 'zomerklankenStaff')
  const org = await openPortal(page)
  await page.goto(`/o/${org}/branding`)
  await expect(page.getByText('Enkel organisatiebeheerders kunnen de branding wijzigen.')).toBeVisible()
  await expect(page.getByLabel(field('Primaire kleur'))).toBeDisabled()
})
