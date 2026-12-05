import type { EventStatus, InvitationStatus, MembershipStatus, OrganizationStatus, SubscriptionStatus, UserStatus } from './types'

/** Dutch labels for API enums (the API returns stable keys, the UI translates them). */
export const eventStatusLabels: Record<EventStatus, string> = {
  draft: 'Concept',
  published: 'Gepubliceerd',
  live: 'Live',
  closed: 'Afgelopen',
  cancelled: 'Geannuleerd',
  archived: 'Gearchiveerd',
}

export const eventTransitionLabels: Record<EventStatus, string> = {
  draft: 'Terug naar concept',
  published: 'Publiceren',
  live: 'Live zetten',
  closed: 'Afsluiten',
  cancelled: 'Evenement annuleren',
  archived: 'Archiveren',
}

export const organizationStatusLabels: Record<OrganizationStatus, string> = {
  pending: 'In afwachting',
  active: 'Actief',
  suspended: 'Opgeschort',
  closed: 'Gesloten',
}

export const membershipStatusLabels: Record<MembershipStatus, string> = { active: 'Actief', suspended: 'Geblokkeerd' }
export const userStatusLabels: Record<UserStatus, string> = { active: 'Actief', disabled: 'Gedeactiveerd' }

export const invitationStatusLabels: Record<InvitationStatus, string> = {
  pending: 'Openstaand',
  accepted: 'Aanvaard',
  revoked: 'Ingetrokken',
  expired: 'Verlopen',
}

export const subscriptionStatusLabels: Record<SubscriptionStatus, string> = {
  trialing: 'Proefperiode',
  active: 'Actief',
  past_due: 'Betaling achterstallig',
  cancelled: 'Opgezegd',
}

export const roleLabels: Record<string, string> = {
  organization_admin: 'Organisatiebeheerder',
  event_manager: 'Eventmanager',
  staff: 'Medewerker',
  'event.event_manager': 'Eventmanager (event)',
  'event.staff': 'Medewerker (event)',
}

export function roleLabel(key: string): string {
  return roleLabels[key] ?? key
}

export type Tone = 'neutral' | 'success' | 'warning' | 'danger' | 'info' | 'brand'

export const statusTones: Record<string, Tone> = {
  draft: 'neutral',
  published: 'info',
  live: 'success',
  closed: 'neutral',
  cancelled: 'danger',
  archived: 'neutral',
  pending: 'warning',
  active: 'success',
  suspended: 'danger',
  disabled: 'danger',
  accepted: 'success',
  revoked: 'neutral',
  expired: 'neutral',
  trialing: 'info',
  past_due: 'warning',
  // SaaS and white-label
  trial: 'info',
  no_plan: 'neutral',
  verified: 'success',
  failed: 'danger',
  requested: 'warning',
  in_progress: 'info',
  in_review: 'info',
  retired: 'neutral',
  queued: 'neutral',
  building: 'info',
  submitted: 'info',
  released: 'success',
  rejected: 'danger',
  approved: 'success',
  void: 'neutral',
}

/** Readable Dutch description of an audit action key. */
export const auditActionLabels: Record<string, string> = {
  'auth.registered': 'Account aangemaakt',
  'auth.login': 'Aangemeld',
  'auth.login_failed': 'Mislukte aanmelding',
  'auth.logout': 'Afgemeld',
  'auth.logout_all': 'Overal afgemeld',
  'auth.password_changed': 'Wachtwoord gewijzigd',
  'auth.password_reset': 'Wachtwoord hersteld',
  'auth.password_reset_requested': 'Wachtwoordherstel aangevraagd',
  'organization.created': 'Organisatie aangemaakt',
  'organization.app-icon_uploaded': 'App-icoon geüpload',
  'organization.app-icon_removed': 'App-icoon verwijderd',
  'organization.welcome-image_uploaded': 'Welkomstbeeld geüpload',
  'organization.welcome-image_removed': 'Welkomstbeeld verwijderd',
  'white_label.domain_added': 'Domeinnaam toegevoegd',
  'white_label.domain_verified': 'Domeinnaam geverifieerd',
  'white_label.domain_verification_failed': 'Verificatie domeinnaam mislukt',
  'white_label.domain_removed': 'Domeinnaam verwijderd',
  'white_label.domain_disabled': 'Domeinnaam uitgeschakeld door het platform',
  'white_label.domain_enabled': 'Domeinnaam opnieuw toegelaten',
  'white_label.app_created': 'App aangemaakt',
  'white_label.app_updated': 'App gewijzigd',
  'white_label.app_requested': 'App aangevraagd',
  'white_label.app_icon_uploaded': 'App-icoon geüpload',
  'white_label.app_deleted': 'App verwijderd',
  'white_label.app_configured': 'Store-gegevens van de app ingesteld',
  'white_label.app_status_changed': 'Status van de app gewijzigd',
  'white_label.release_registered': 'Release geregistreerd',
  'white_label.release_updated': 'Release bijgewerkt',
  'customer.module_override': 'Module-uitzondering ingesteld',
  'customer.limit_override': 'Limiet-uitzondering ingesteld',
  'organization.updated': 'Organisatie gewijzigd',
  'organization.status_changed': 'Status organisatie gewijzigd',
  'organization.branding_updated': 'Branding gewijzigd',
  'organization.logo_uploaded': 'Logo geüpload',
  'organization.logo_removed': 'Logo verwijderd',
  'invitation.created': 'Lid uitgenodigd',
  'member.updated': 'Lid gewijzigd',
  'member.removed': 'Lid verwijderd',
  'member.left': 'Lid vertrokken',
  'invitation.accepted': 'Uitnodiging aanvaard',
  'invitation.revoked': 'Uitnodiging ingetrokken',
  'event.created': 'Evenement aangemaakt',
  'event.updated': 'Evenement gewijzigd',
  'event.status_changed': 'Status evenement gewijzigd',
  'event.deleted': 'Evenement verwijderd',
  'event_member.added': 'Teamlid toegevoegd',
  'event_member.updated': 'Teamlid gewijzigd',
  'event_member.removed': 'Teamlid verwijderd',
  'user.profile_updated': 'Profiel gewijzigd',
  'plan.created': 'Plan aangemaakt',
  'plan.updated': 'Plan gewijzigd',
  'subscription.changed': 'Abonnement gewijzigd',
  'user.status_changed': 'Status gebruiker gewijzigd',
  'platform.settings_updated': 'Platforminstellingen gewijzigd',
  'platform_admin.granted': 'Platformbeheerder toegekend',
  'platform_admin.revoked': 'Platformbeheerder ingetrokken',
  'visitor.registered': 'Bezoeker geregistreerd',
  'visitor.login': 'Bezoeker aangemeld',
  'visitor.login_failed': 'Mislukte aanmelding bezoeker',
  'visitor.logout': 'Bezoeker afgemeld',
  'visitor.password_reset_requested': 'Wachtwoordherstel bezoeker aangevraagd',
  'visitor.password_reset': 'Wachtwoord bezoeker hersteld',
  'visitor.password_changed': 'Wachtwoord bezoeker gewijzigd',
  'visitor.profile_updated': 'Profiel bezoeker gewijzigd',
  'visitor.device_revoked': 'Toestel bezoeker afgemeld',
  'wallet.created': 'Wallet geopend',
  'wallet.qr_issued': 'QR-code aangemaakt',
  'wallet.qr_renewed': 'QR-code vernieuwd',
  'wallet.qr_blocked': 'QR-code geblokkeerd',
  'topup.prepared': 'Opwaardering voorbereid',
}

export function auditLabel(action: string): string {
  return auditActionLabels[action] ?? action
}
