import { expect, type Browser, type Page } from '@playwright/test'
import { accounts, authFile, DEMO_PASSWORD, type Account } from './accounts'

export { accounts, authFile, DEMO_PASSWORD, type Account }

/** Logs in through the form. Use sparingly: logins are rate limited (5 per minute per account). */
export async function login(page: Page, email: string, password = DEMO_PASSWORD): Promise<void> {
  await page.goto('/login')
  await page.getByLabel(field('E-mailadres')).fill(email)
  await page.getByLabel(field('Wachtwoord')).fill(password)
  await page.getByRole('button', { name: 'Aanmelden' }).click()
}

/** Opens the portal with a stored session and returns the id of the organization it lands on. */
export async function openPortal(page: Page): Promise<string> {
  await page.goto('/')
  await expect(page).toHaveURL(/\/o\/[0-9a-f-]{36}/)
  return /\/o\/([0-9a-f-]{36})/.exec(page.url())![1]!
}

/** A page signed in as the given demo account, on the portal. */
export async function portalPageAs(browser: Browser, account: Account): Promise<Page> {
  const context = await browser.newContext({ baseURL: 'http://127.0.0.1:5173', storageState: authFile(account), locale: 'nl-BE', timezoneId: 'Europe/Brussels' })
  return context.newPage()
}

export const unique = (prefix: string) => `${prefix} ${Date.now().toString(36)}`

/** Accessible label of a form field; required fields show a trailing " *". */
export const field = (label: string) => new RegExp(`^${label.replace(/[.*+?^${}()|[\]\\/]/g, '\\$&')}( \\*)?$`)
