import type { User } from '@eventos/web-core'

/**
 * UI-level gate for the admin console. The API is the real boundary: every /admin route
 * answers 404 to anyone who is not a Platform Superadmin (or not on the IP allowlist).
 */
export function isPlatformAdmin(user: User | null | undefined): user is User {
  return Boolean(user && user.status === 'active' && user.is_platform_admin)
}

/** Allowed organization status changes (mirrors OrganizationStatus::allowedTransitions in the backend). */
export const organizationTransitions = {
  pending: ['active', 'closed'],
  active: ['suspended', 'closed'],
  suspended: ['active', 'closed'],
  closed: [],
} as const satisfies Record<string, readonly string[]>

export type OrganizationTransitionSource = keyof typeof organizationTransitions

export const organizationTransitionLabels: Record<string, string> = {
  active: 'Activeren',
  suspended: 'Opschorten',
  closed: 'Sluiten',
}

/** A status change that needs a reason in the audit trail (the API enforces this too). */
export function transitionNeedsReason(target: string): boolean {
  return target === 'suspended' || target === 'closed'
}
