import type { Branding, Subscription } from '@eventos/web-core'
import type { LimitState, ModuleState, UsageReport } from '@eventos/web-core'

/** Admin API shapes for customers, finance and invoices (docs/SAAS.md). */
export interface CustomerRow {
  id: string
  name: string
  slug: string
  country: string
  organization_status: string
  customer_status: string
  plan: { key: string; name: string } | null
  subscription_status: string | null
  trial_ends_at: string | null
  mrr: { amount: number; currency: string }
  usage: { members: number; events: number; events_live: number }
  volume_30d: { amount: number; currency: string }
  created_at: string
}

export interface InvoiceLine {
  id: number
  kind: 'plan' | 'transaction_fee' | 'adjustment'
  description: string
  quantity: number
  unit_amount: number
  amount: number
  reason: string | null
}

export interface InvoiceDraft {
  id: string
  period: string
  status: 'draft' | 'approved' | 'void'
  total: { amount: number; currency: string }
  generated_at: string
  approved_at: string | null
  voided_at: string | null
  void_reason: string | null
  external_reference: string | null
  organization?: { id: string; name: string }
  lines?: InvoiceLine[]
  basis?: Record<string, unknown>
}

export interface CustomerDetail {
  id: string
  name: string
  slug: string
  legal_name: string | null
  vat_number: string | null
  country: string
  default_currency: string
  organization_status: string
  status_reason: string | null
  customer_status: string
  created_at: string
  branding: Branding
  subscription: (Subscription & { status_reason: string | null; status_changed_at: string | null }) | null
  subscription_history: Subscription[]
  modules: ModuleState[]
  limits: (LimitState & { source: string })[]
  usage: UsageReport
  billing: { drafts: InvoiceDraft[]; approved_total_12m: number }
}

export interface FinanceOverview {
  currency: string
  recurring: { mrr: number; arr: number; past_due_mrr: number; trial_mrr: number }
  months: { month: string; pos_volume: number; topup_volume: number; sales_count: number; billing_draft: number; billing_approved: number }[]
  top_customers_30d: { id: string; name: string; pos_volume: number; sales_count: number }[]
  billing_open: { drafts: number; total: number }
}

export const invoiceStatusLabels: Record<string, string> = { draft: 'Concept', approved: 'Goedgekeurd', void: 'Geannuleerd' }

export function previousMonth(): string {
  const d = new Date()
  d.setUTCDate(1)
  d.setUTCMonth(d.getUTCMonth() - 1)
  return d.toISOString().slice(0, 7)
}

export function monthLabel(period: string): string {
  const [y, m] = period.split('-').map(Number)
  return new Date(Date.UTC(y!, (m ?? 1) - 1, 1)).toLocaleDateString('nl-BE', { month: 'long', year: 'numeric', timeZone: 'UTC' })
}

/** "12,50" → 1250 (minor units); accepts a leading minus. */
export function parseAmount(input: string): number {
  return Math.round(Number(String(input).trim().replace(/\./g, '').replace(',', '.')) * 100)
}
