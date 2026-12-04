import { beforeEach, describe, expect, it, vi } from 'vitest'
import type { MyOrganization } from '@eventos/web-core'

const get = vi.fn()
vi.mock('../src/api', () => ({ api: { get } }))

const membership = (id: string, permissions: string[], primary = '#E11D48'): MyOrganization => ({
  organization: {
    id, name: `Org ${id}`, slug: id, legal_name: null, vat_number: null, country: 'BE', default_currency: 'EUR',
    default_timezone: 'Europe/Brussels', default_locale: 'nl', status: 'active', status_changed_at: null, created_at: '',
    branding: { display_name: null, primary_color: primary, accent_color: '#F59E0B', logo_url: null },
  },
  membership: { id: `m-${id}`, role: 'staff', status: 'active', permissions },
})

describe('organization context', () => {
  beforeEach(() => {
    vi.resetModules()
    get.mockResolvedValue({ data: [membership('a', ['organization.view']), membership('b', ['organization.view', 'members.view'], '#0F766E')] })
  })

  it('selects only organizations the user belongs to and applies their branding', async () => {
    const store = await import('../src/organizations')
    await store.loadOrganizations()

    expect(store.selectOrganization('unknown')).toBeNull()
    expect(document.documentElement.style.getPropertyValue('--brand-primary')).toBe('#4F46E5')

    expect(store.selectOrganization('b')?.organization.name).toBe('Org b')
    expect(document.documentElement.style.getPropertyValue('--brand-primary')).toBe('#0F766E')
  })

  it('checks permissions against the membership of the current organization only', async () => {
    const store = await import('../src/organizations')
    await store.loadOrganizations()

    store.selectOrganization('a')
    expect(store.can('members.view')).toBe(false)
    store.selectOrganization('b')
    expect(store.can('members.view')).toBe(true)
    store.selectOrganization(null)
    expect(store.can('organization.view')).toBe(false)
  })
})
