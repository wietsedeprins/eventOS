import { ref } from 'vue'
import type { Branding, Item, PlatformInfo } from '@eventos/web-core'
import { api } from './api'

/** Public platform settings (name, whether self-registration is open, announcement banner). */
export const platform = ref<PlatformInfo>({
  platform_name: 'EventOS',
  support_email: null,
  allow_registration: true,
  allow_organization_creation: true,
  announcement: null,
})

export async function loadPlatform(): Promise<void> {
  try {
    platform.value = (await api.get<Item<PlatformInfo>>('/platform')).data
    document.title = `${platform.value.platform_name} – Organizer Portal`
  } catch {
    // Defaults are fine when the endpoint is unreachable; pages show their own errors.
  }
}

/**
 * The brand of the host the portal is opened on (docs/WHITE-LABEL.md §4). On a customer's own
 * portal domain the login screen already shows the customer's name, logo and colours.
 */
export interface HostBrand {
  organization: { id: string; name: string }
  branding: Branding
}
export const hostBrand = ref<HostBrand | null>(null)

export async function loadHostBrand(): Promise<HostBrand | null> {
  try {
    const data = (await api.get<Item<{ mode: 'central' | 'organization'; purpose?: string; organization: HostBrand['organization'] | null; branding: Branding | null }>>('/public/app-config')).data
    hostBrand.value = data.mode === 'organization' && data.purpose === 'portal' && data.organization && data.branding
      ? { organization: data.organization, branding: data.branding }
      : null
  } catch {
    hostBrand.value = null
  }
  return hostBrand.value
}
