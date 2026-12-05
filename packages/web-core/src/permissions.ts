/** Permission keys (mirror of apps/backend/src/Modules/Identity/Authorization/Permissions.php). */
export const Permission = {
  OrganizationView: 'organization.view',
  OrganizationUpdate: 'organization.update',
  MembersView: 'members.view',
  MembersInvite: 'members.invite',
  MembersUpdate: 'members.update',
  MembersRemove: 'members.remove',
  RolesView: 'roles.view',
  EventsViewAll: 'events.view_all',
  EventsCreate: 'events.create',
  EventsManageAll: 'events.manage_all',
  SubscriptionView: 'subscription.view',
  AuditView: 'audit.view',
} as const

export type PermissionKey = (typeof Permission)[keyof typeof Permission]

/**
 * The UI only uses permissions to hide controls a user cannot use.
 * The API enforces every rule again: this is convenience, not security.
 */
export function hasPermission(permissions: readonly string[] | undefined, key: string): boolean {
  return permissions?.includes(key) ?? false
}
