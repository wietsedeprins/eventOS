import { computed, ref } from 'vue'
import { applyBrand, DEFAULT_BRAND, hasPermission, type Entitlements, type Item, type MyOrganization, type Organization } from '@eventos/web-core'
import { api } from './api'
import { hostBrand } from './platform'

/**
 * The organizations of the signed-in user and the one currently opened.
 * The current organization comes from the URL (/o/:org); the API checks membership on every request.
 */
const mine = ref<MyOrganization[] | null>(null)
const currentId = ref<string | null>(null)

export const organizations = computed(() => mine.value ?? [])
export const current = computed(() => mine.value?.find((m) => m.organization.id === currentId.value) ?? null)
export const currentOrganization = computed(() => current.value?.organization ?? null)

/** Modules and limits of the current organization's plan (the API enforces them again). */
const entitlementsByOrg = ref<Record<string, Entitlements>>({})
export const entitlements = computed(() => (currentId.value ? entitlementsByOrg.value[currentId.value] ?? null : null))

/** Unknown (still loading or failed): shown, so nothing disappears by accident; the API decides. */
export function hasModule(key: string): boolean {
  return entitlements.value?.modules.find((m) => m.key === key)?.enabled ?? true
}

export async function loadEntitlements(orgId: string, force = false): Promise<Entitlements | null> {
  if (entitlementsByOrg.value[orgId] && !force) return entitlementsByOrg.value[orgId]
  try {
    const data = (await api.get<Item<Entitlements>>(`/organizations/${orgId}/entitlements`)).data
    entitlementsByOrg.value = { ...entitlementsByOrg.value, [orgId]: data }
    return data
  } catch {
    return null
  }
}

export function can(permission: string): boolean {
  return hasPermission(current.value?.membership.permissions, permission)
}

export async function loadOrganizations(force = false): Promise<MyOrganization[]> {
  if (mine.value && !force) return mine.value
  mine.value = (await api.get<{ data: MyOrganization[] }>('/me/organizations')).data
  return mine.value
}

export function selectOrganization(id: string | null): MyOrganization | null {
  currentId.value = id
  const selected = current.value
  // Outside an organization on a customer's own domain, keep that customer's brand.
  const branding = selected?.organization.branding ?? hostBrand.value?.branding
  applyBrand(branding ? { primary: branding.primary_color, accent: branding.accent_color } : DEFAULT_BRAND)
  return selected
}

/** Replace one organization in the cached list (after editing details or branding). */
export function updateOrganization(organization: Organization): void {
  if (!mine.value) return
  mine.value = mine.value.map((m) =>
    m.organization.id === organization.id ? { ...m, organization: { ...m.organization, ...organization } } : m,
  )
  if (currentId.value === organization.id) selectOrganization(organization.id)
}

export function resetOrganizations(): void {
  mine.value = null
  entitlementsByOrg.value = {}
  selectOrganization(null)
}
