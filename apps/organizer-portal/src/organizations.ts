import { computed, ref } from 'vue'
import { applyBrand, DEFAULT_BRAND, hasPermission, type MyOrganization, type Organization } from '@eventos/web-core'
import { api } from './api'

/**
 * The organizations of the signed-in user and the one currently opened.
 * The current organization comes from the URL (/o/:org); the API checks membership on every request.
 */
const mine = ref<MyOrganization[] | null>(null)
const currentId = ref<string | null>(null)

export const organizations = computed(() => mine.value ?? [])
export const current = computed(() => mine.value?.find((m) => m.organization.id === currentId.value) ?? null)
export const currentOrganization = computed(() => current.value?.organization ?? null)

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
  const branding = selected?.organization.branding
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
  selectOrganization(null)
}
