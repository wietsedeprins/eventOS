export const DEMO_PASSWORD = 'EventOS-demo-2027'

export const accounts = {
  platformAdmin: 'admin@eventos.test',
  zomerklankenAdmin: 'beheerder@zomerklanken.test',
  zomerklankenManager: 'eventmanager@zomerklanken.test',
  zomerklankenStaff: 'medewerker@zomerklanken.test',
  stadsfeestenAdmin: 'beheerder@stadsfeesten-noord.test',
} as const

export type Account = keyof typeof accounts

/** Stored session of a demo account (written by global-setup.ts). */
export const authFile = (account: Account) => `.auth/${account}.json`
