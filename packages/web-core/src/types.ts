/** Response shapes of the EventOS API v1 (see apps/backend, docs/API.md). */

export interface Paginated<T> {
  data: T[]
  meta: { next_cursor: string | null; prev_cursor: string | null; per_page: number; path?: string }
  links?: Record<string, string | null>
}

export interface Item<T> {
  data: T
}

export type UserStatus = 'active' | 'disabled'
export type OrganizationStatus = 'pending' | 'active' | 'suspended' | 'closed'
export type MembershipStatus = 'active' | 'suspended'
export type EventStatus = 'draft' | 'published' | 'live' | 'closed' | 'cancelled' | 'archived'
export type InvitationStatus = 'pending' | 'accepted' | 'revoked' | 'expired'
export type SubscriptionStatus = 'trialing' | 'active' | 'past_due' | 'cancelled'

export interface User {
  id: string
  name: string
  email: string
  locale: string
  status: UserStatus
  email_verified: boolean
  is_platform_admin: boolean
  last_login_at?: string | null
  created_at: string
}

export interface AuthResult {
  token: string | null
  token_type: 'session' | 'Bearer'
  expires_at: string | null
}

export type Translations = Partial<Record<'nl' | 'en' | 'fr' | 'de', string>>

export interface Typography {
  font_family: string
  heading_font_family: string
  body_css: string
  heading_css: string
}

export interface Branding {
  display_name: string | null
  primary_color: string
  accent_color: string
  logo_url: string | null
  /** White-label (optional in older responses). */
  typography?: Typography
  welcome?: { title: Translations; text: Translations; image_url: string | null }
  app_icon_url?: string | null
  /** Only for those who may manage the branding. */
  email?: { sender_name: string | null; reply_to: string | null; footer: string | null }
}

export interface Organization {
  id: string
  name: string
  slug: string
  legal_name: string | null
  vat_number: string | null
  country: string
  default_currency: string
  default_timezone: string
  default_locale: string
  status: OrganizationStatus
  status_reason?: string | null
  status_changed_at: string | null
  members_count?: number
  branding?: Branding
  created_at: string
}

export interface MyOrganization {
  organization: Organization
  membership: { id: string; role: string; status: MembershipStatus; permissions: string[] }
}

export interface Role {
  key: string
  name: string
  scope: 'organization' | 'event'
  description: string | null
  permissions: string[]
}

export interface PersonRef {
  id: string
  name: string
  email: string
}

export interface Member {
  id: string
  user: PersonRef
  role: string
  status: MembershipStatus
  joined_at: string | null
}

export interface Invitation {
  id: string
  email: string
  role: string
  status: InvitationStatus
  invited_by: string | null
  expires_at: string
  created_at: string
}

export interface InvitationPreview {
  organization: { name: string }
  email: string
  role: string
  account_exists: boolean
  expires_at: string
}

export interface EventLocation {
  venue: string | null
  address_line: string | null
  postal_code: string | null
  city: string | null
  country: string | null
  latitude: number | null
  longitude: number | null
}

export interface EventSummary {
  id: string
  name: string
  slug: string
  description: string | null
  /** Practical information shown to visitors in the visitor app. */
  visitor_info: string | null
  venue: string | null
  location: EventLocation
  starts_at: string
  ends_at: string
  timezone: string
  currency: string
  status: EventStatus
  is_editable: boolean
  allowed_transitions: EventStatus[]
  status_changed_at: string | null
  organization?: { id: string; name: string }
  /** Only on single-event responses. */
  abilities?: { update: boolean; change_status: boolean; delete: boolean; view_members: boolean; manage_members: boolean; manage_content?: boolean }
  created_at: string
}

export interface EventMember {
  id: string
  user: PersonRef
  role: string
  created_at: string
}

export interface Plan {
  id: string
  key: string
  name: string
  description: string | null
  price_monthly: { amount: number; currency: string }
  trial_days: number
  limits: Record<string, number>
  modules?: string[] | null
  transaction_fee_bps?: number
  sort_order?: number
  is_default: boolean
  is_active: boolean
}

export interface Subscription {
  id: string
  plan: Plan
  status: SubscriptionStatus
  trial_ends_at: string | null
  started_at: string
  ended_at: string | null
  organization?: { id: string; name: string; status: OrganizationStatus }
}

export interface AuditEntry {
  id: string
  action: string
  actor: { type: 'user' | 'visitor' | 'system'; id: string | null; name?: string | null }
  subject: { type: string; id: string | null } | null
  organization?: { id: string; name: string } | null
  metadata: Record<string, unknown> | null
  ip: string | null
  request_id: string | null
  created_at: string
}

export interface Dashboard {
  organization: Organization
  membership: { role: string; permissions: string[] }
  stats: {
    events_total: number
    events_by_status: Record<EventStatus, number>
    events_upcoming: number
    members_active: number | null
    invitations_pending: number | null
  }
  upcoming_events: EventSummary[]
  subscription: Subscription | null
  recent_activity: AuditEntry[] | null
}

export interface PlatformInfo {
  platform_name: string
  support_email: string | null
  allow_registration: boolean
  allow_organization_creation: boolean
  announcement: string | null
}

export type PlatformSettings = PlatformInfo

export interface PlatformStats {
  organizations: { total: number; by_status: Record<OrganizationStatus, number> }
  users: { total: number; by_status: Record<UserStatus, number>; platform_admins: number; active_last_30_days: number }
  events: { total: number; by_status: Record<EventStatus, number>; upcoming: number }
  subscriptions: { by_plan: { key: string; name: string; count: number }[]; mrr: { amount: number; currency: string } }
  growth: { week: string; organizations: number; users: number }[]
}

export interface AdminOrganizationDetail extends Organization {
  counts: { members: number; events: number; events_live: number; invitations_pending: number }
  administrators: { id: string; name: string; email: string; membership_status: MembershipStatus }[]
  subscription: Subscription | null
}

export interface AdminUserDetail extends User {
  memberships: {
    id: string
    organization: { id: string; name: string; status: OrganizationStatus }
    role: string
    status: MembershipStatus
    joined_at: string | null
  }[]
  active_tokens: number
}
