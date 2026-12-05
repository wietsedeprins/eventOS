import { expect, test } from '@playwright/test'
import { authFile, field, openPortal, unique } from './helpers'

test.use({ storageState: authFile('zomerklankenAdmin') })

test('an organizer creates, edits, publishes and archives an event', async ({ page }) => {
  const org = await openPortal(page)
  const name = unique('E2E Testevenement')

  // Create: starts as a draft.
  await page.goto(`/o/${org}/events/new`)
  await page.getByLabel(field('Naam')).fill(name)
  await page.getByLabel(field('Start')).fill('2027-09-10T18:00')
  await page.getByLabel(field('Einde')).fill('2027-09-11T02:00')
  await page.getByLabel(field('Locatie / zaal')).fill('Vooruit')
  await page.getByLabel(field('Gemeente')).fill('Gent')
  await page.getByRole('button', { name: 'Evenement aanmaken' }).click()

  await expect(page.getByRole('heading', { name })).toBeVisible()
  await expect(page.getByText('Concept').first()).toBeVisible()
  // Times are shown in the event's own timezone.
  await expect(page.getByText(/10 sep 2027, 18:00/).first()).toBeVisible()

  // Edit the location.
  await page.getByRole('link', { name: 'Bewerken' }).click()
  await page.getByLabel(field('Locatie / zaal')).fill('Handelsbeurs')
  await page.getByLabel(field('Adres')).fill('Kouter 29')
  await page.getByRole('button', { name: /opslaan/i }).click()
  await expect(page.getByText('Wijzigingen opgeslagen.')).toBeVisible()
  await page.getByRole('link', { name: 'Overzicht' }).click()
  await expect(page.getByText('Handelsbeurs').first()).toBeVisible()

  // Publish, then close and archive.
  await page.getByRole('button', { name: 'Publiceren' }).click()
  const dialog = page.getByRole('dialog')
  if (await dialog.isVisible().catch(() => false)) await dialog.getByRole('button', { name: 'Publiceren' }).click()
  await expect(page.getByText('Gepubliceerd').first()).toBeVisible()

  await page.getByRole('button', { name: 'Evenement annuleren' }).click()
  await page.getByRole('dialog').getByRole('button', { name: 'Evenement annuleren' }).click()
  await expect(page.getByText('Geannuleerd').first()).toBeVisible()

  await page.getByRole('button', { name: 'Archiveren' }).click()
  await page.getByRole('dialog').getByRole('button', { name: 'Archiveren' }).click()
  await expect(page.getByText('Gearchiveerd').first()).toBeVisible()
  await expect(page.getByRole('link', { name: 'Bewerken' })).toHaveCount(0)

  // Archived events are hidden from the default list, but shown under "Gearchiveerd".
  await page.goto(`/o/${org}/events`)
  await expect(page.getByText('Zomerklanken Festival 2027')).toBeVisible()
  await expect(page.getByText(name)).toHaveCount(0)
  await page.getByRole('button', { name: 'Gearchiveerd' }).click()
  await expect(page.getByText(name)).toBeVisible()
})

test('a draft that is not needed can be deleted', async ({ page }) => {
  const org = await openPortal(page)
  const name = unique('E2E Verwijderen')
  await page.goto(`/o/${org}/events/new`)
  await page.getByLabel(field('Naam')).fill(name)
  await page.getByLabel(field('Start')).fill('2027-10-01T10:00')
  await page.getByLabel(field('Einde')).fill('2027-10-01T18:00')
  await page.getByRole('button', { name: 'Evenement aanmaken' }).click()
  await expect(page.getByRole('heading', { name })).toBeVisible()

  await page.getByRole('button', { name: 'Verwijderen' }).click()
  await page.getByRole('dialog').getByRole('button', { name: /Verwijderen/ }).click()
  await expect(page).toHaveURL(new RegExp(`/o/${org}/events$`))
  await expect(page.getByText(name)).toHaveCount(0)
})

test('the event form validates times', async ({ page }) => {
  const org = await openPortal(page)
  await page.goto(`/o/${org}/events/new`)
  await page.getByLabel(field('Naam')).fill(unique('E2E Ongeldig'))
  await page.getByLabel(field('Start')).fill('2027-10-02T18:00')
  await page.getByLabel(field('Einde')).fill('2027-10-02T10:00')
  await page.getByRole('button', { name: 'Evenement aanmaken' }).click()
  await expect(page.getByRole('alert').first()).toBeVisible()
  await expect(page).toHaveURL(/\/events\/new$/)
})
