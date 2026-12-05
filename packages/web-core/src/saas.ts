/** SaaS and white-label shapes (docs/SAAS.md, docs/WHITE-LABEL.md, docs/BRANDED-APPS.md). */

export const ModuleKey = {
  Pos: 'pos',
  Cashless: 'cashless',
  Offline: 'offline',
  Experience: 'experience',
  Push: 'push',
  WhiteLabel: 'white_label',
  BrandedApp: 'branded_app',
} as const
export type ModuleKey = (typeof ModuleKey)[keyof typeof ModuleKey]

export type ModuleSource = 'plan' | 'override' | 'no_plan' | 'cancelled'

export interface ModuleState {
  key: string
  name: string
  description: string
  enabled: boolean
  source: ModuleSource
}

export interface LimitState {
  key: string
  name: string
  limit: number | null
  used: number
  source?: ModuleSource
}

export interface Entitlements {
  plan: { key: string; name: string } | null
  subscription_status: string | null
  modules: ModuleState[]
  limits: LimitState[]
}

export interface UsageDay {
  day: string
  recorded: boolean
  members: number | null
  events: number | null
  events_live: number | null
  terminals: number | null
  sales_count: number
  sales_volume: number
  topup_volume: number
  wallets_created: number
}

export interface UsageReport {
  days: number
  series: UsageDay[]
  today: { sales_count: number; sales_volume: number; topup_volume: number; wallets_created: number }
  totals: { sales_count: number; sales_volume: number; topup_volume: number; wallets_created: number }
}

export type CustomerStatus = 'trial' | 'active' | 'past_due' | 'suspended' | 'cancelled' | 'closed' | 'no_plan' | 'pending'

export const customerStatusLabels: Record<string, string> = {
  trial: 'Proefperiode',
  active: 'Actief',
  past_due: 'Betaling achterstallig',
  suspended: 'Opgeschort',
  cancelled: 'Opgezegd',
  closed: 'Afgesloten',
  no_plan: 'Geen abonnement',
  pending: 'In afwachting',
}

export type DomainStatus = 'pending' | 'verified' | 'failed' | 'disabled'
export type DomainPurpose = 'portal' | 'visitor_web'

export interface CustomDomain {
  id: string
  hostname: string
  purpose: DomainPurpose
  status: DomainStatus
  verification: { type: 'TXT'; name: string; value: string }
  cname_target: string | null
  verified_at: string | null
  last_checked_at: string | null
  last_error: string | null
  disabled_reason: string | null
  created_at: string | null
  organization?: { id: string; name: string }
}

export const domainStatusLabels: Record<DomainStatus, string> = {
  pending: 'Te verifiëren',
  verified: 'Actief',
  failed: 'Verificatie mislukt',
  disabled: 'Uitgeschakeld',
}

export const domainPurposeLabels: Record<DomainPurpose, string> = {
  portal: 'Organisatorportaal',
  visitor_web: 'Bezoekerswebsite',
}

export type BrandedAppStatus = 'draft' | 'requested' | 'in_progress' | 'in_review' | 'live' | 'suspended' | 'retired'

export interface BrandedAppRelease {
  id: string
  platform: 'ios' | 'android'
  version: string
  build_number: number
  track: 'internal' | 'beta' | 'production'
  status: 'queued' | 'building' | 'submitted' | 'released' | 'failed' | 'rejected'
  source_commit: string | null
  notes: string | null
  ci_run_url: string | null
  created_at: string | null
  updated_at: string | null
}

export interface BrandedApp {
  id: string
  key: string
  app_name: string
  store_name: string | null
  event: { id: string; name: string } | null
  scope: 'organization' | 'event'
  publisher: 'eventos' | 'organization'
  status: BrandedAppStatus
  status_reason: string | null
  ios_bundle_id: string | null
  android_application_id: string | null
  icon_url: string | null
  has_own_icon: boolean
  splash_color: string | null
  requested_at: string | null
  created_at: string | null
  updated_at: string | null
  releases?: BrandedAppRelease[]
  organization?: { id: string; name: string }
}

export const brandedAppStatusLabels: Record<BrandedAppStatus, string> = {
  draft: 'Concept',
  requested: 'Aangevraagd',
  in_progress: 'In productie',
  in_review: 'Bij de stores',
  live: 'Live',
  suspended: 'Opgeschort',
  retired: 'Stopgezet',
}

export const releaseStatusLabels: Record<BrandedAppRelease['status'], string> = {
  queued: 'In wachtrij',
  building: 'Wordt gebouwd',
  submitted: 'Ingediend',
  released: 'Gepubliceerd',
  failed: 'Mislukt',
  rejected: 'Geweigerd',
}

/** The fonts a customer can choose (mirror of apps/backend/src/Shared/Branding/Typography.php). */
export const FONTS: { key: string; name: string; css: string }[] = [
  { key: 'system', name: 'Systeemlettertype', css: 'ui-sans-serif, system-ui, -apple-system, "Segoe UI", Roboto, sans-serif' },
  { key: 'inter', name: 'Inter', css: '"Inter", ui-sans-serif, system-ui, sans-serif' },
  { key: 'roboto', name: 'Roboto', css: '"Roboto", ui-sans-serif, system-ui, sans-serif' },
  { key: 'open_sans', name: 'Open Sans', css: '"Open Sans", ui-sans-serif, system-ui, sans-serif' },
  { key: 'lato', name: 'Lato', css: '"Lato", ui-sans-serif, system-ui, sans-serif' },
  { key: 'montserrat', name: 'Montserrat', css: '"Montserrat", ui-sans-serif, system-ui, sans-serif' },
  { key: 'poppins', name: 'Poppins', css: '"Poppins", ui-sans-serif, system-ui, sans-serif' },
  { key: 'merriweather', name: 'Merriweather', css: '"Merriweather", ui-serif, Georgia, serif' },
  { key: 'playfair_display', name: 'Playfair Display', css: '"Playfair Display", ui-serif, Georgia, serif' },
]

export function fontCss(key: string | null | undefined): string {
  return FONTS.find((f) => f.key === key)?.css ?? FONTS[0]!.css
}

/** Basis points as a percentage, e.g. 150 → "1,50 %". */
export function formatBps(bps: number | null | undefined): string {
  return `${((bps ?? 0) / 100).toLocaleString('nl-BE', { minimumFractionDigits: 2, maximumFractionDigits: 2 })} %`
}
