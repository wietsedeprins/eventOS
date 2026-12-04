import { describe, expect, it } from 'vitest'
import type { User } from '@eventos/web-core'
import { isPlatformAdmin, organizationTransitions, transitionNeedsReason } from '../src/access'

const user = (overrides: Partial<User>): User => ({
  id: 'u1', name: 'Test', email: 't@example.com', locale: 'nl', status: 'active',
  email_verified: true, is_platform_admin: false, created_at: '2027-01-01T00:00:00Z', ...overrides,
})

describe('isPlatformAdmin', () => {
  it('only lets active platform admins into the console', () => {
    expect(isPlatformAdmin(user({ is_platform_admin: true }))).toBe(true)
    expect(isPlatformAdmin(user({ is_platform_admin: false }))).toBe(false)
    expect(isPlatformAdmin(user({ is_platform_admin: true, status: 'disabled' }))).toBe(false)
    expect(isPlatformAdmin(null)).toBe(false)
  })
})

describe('organization status transitions', () => {
  it('mirrors the backend state machine', () => {
    expect(organizationTransitions.pending).toEqual(['active', 'closed'])
    expect(organizationTransitions.active).toEqual(['suspended', 'closed'])
    expect(organizationTransitions.suspended).toEqual(['active', 'closed'])
    expect(organizationTransitions.closed).toEqual([])
  })

  it('requires a reason for suspending and closing', () => {
    expect(transitionNeedsReason('suspended')).toBe(true)
    expect(transitionNeedsReason('closed')).toBe(true)
    expect(transitionNeedsReason('active')).toBe(false)
  })
})
