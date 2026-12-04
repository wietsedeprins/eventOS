# EventOS – Externe integraties

> Status: **Voorstel Sprint 0** · Alle integraties via adapters (ports & adapters) in de eigenaarsmodule of `Integrations` (M17)

## 1. Principes

- Elke externe dienst zit achter een **interface (port)** in het domein; de concrete leverancier is een adapter. Zo is wisselen van PSP of e-mailprovider een configuratiekeuze.
- Inkomende data van derden wordt gevalideerd en vertaald (anti-corruption layer); externe ID's worden opgeslagen in `external_references`.
- Alle uitgaande calls: timeouts, retries met backoff, circuit breaker, idempotency-sleutels waar de leverancier dat ondersteunt; nooit binnen een open DB-transactie.
- Credentials per tenant versleuteld opgeslagen; per omgeving gescheiden (test-/live-accounts).

## 2. Overzicht

| # | Categorie | Integratie | Richting | Module | Doel | Fase |
|---|---|---|---|---|---|---|
| I1 | PSP – online betalingen | **Mollie** (aanbevolen MVP), Stripe, Adyen | ↔ API + webhooks | Payments | Opwaarderingen (Bancontact, iDEAL, kaart, Apple/Google Pay), refunds, connected accounts, payouts, settlementrapporten | MVP |
| I2 | PSP – platform/connect | Mollie Connect / Stripe Connect / Adyen for Platforms | ↔ | Payments, Settlement | Onboarding/KYC organisator, application fees, uitbetaling | MVP |
| I3 | Kaartbetaling aan POS | PSP-terminals (Mollie/Adyen/SumUp), Tap-to-Pay op Android | ↔ SDK | POS, Payments | Kaartbetaling en opwaardering aan de kassa | Fase 2 |
| I4 | E-mail | Postmark / Mailgun EU / Amazon SES (EU-regio) | → | Notifications | Verificatie, bonnen, refund-bevestigingen, white-label afzender (DKIM) | MVP |
| I5 | Push | Firebase Cloud Messaging, APNs | → | Notifications | Saldo-meldingen, eventinfo | MVP |
| I6 | SMS | Bird (MessageBird) / Twilio | → | Notifications, Identity | OTP-login, kritieke meldingen | Fase 2 |
| I7 | Sociale login | Sign in with Apple, Google | ↔ OIDC | Identity | Bezoekerslogin | MVP |
| I8 | Ticketing | CSV-import; adapters voor gangbare ticketingplatformen (bv. Eventbrite, Paylogic, Weezevent, Ticketmaster) | ← webhooks/API | Integrations | Bezoekers en vooraf betaald tegoed koppelen aan tickets | Fase 2 |
| I9 | Boekhouding | CSV/XLSX + UBL-export; later Exact Online, Yuki, Xero, Octopus | → | Reporting, Integrations | Omzet, btw, settlements naar boekhouding tenant | MVP export |
| I10 | E-facturatie | Peppol-accesspoint | → | Billing | Facturen van EventOS aan tenants (BE: B2B-e-facturatie verplicht sinds 2026) | MVP |
| I11 | Fiscale kassasystemen | BE GKS/FDM, DE TSE, FR NF525 (landafhankelijk) | ↔ | POS, Integrations | Fiscale registratie van verkopen | Analyse; per land |
| I12 | NFC-hardware | NTAG21x-polsbanden; DESFire EV3 (fase 2); leveranciers polsbanden | — | Wallet, POS | Betaalmedia; sleutelbeheer DESFire | MVP / fase 2 |
| I13 | Printers | ESC/POS (Bluetooth/USB/ingebouwd, bv. Sunmi) | → | POS | Bonnen, shift-rapporten | MVP |
| I14 | MDM | Android Enterprise-compatibele MDM (bv. Esper, Scalefusion) | ↔ | Devices | Kiosk-modus, app-distributie, remote wipe | MVP (aanbevolen) |
| I15 | App-attestatie | Google Play Integrity, Apple App Attest, Android Key Attestation | ← | Devices, Identity | Echtheid toestel/app | MVP |
| I16 | Error monitoring | Sentry (EU-regio of self-hosted) | → | Alle apps | Foutopvolging | MVP |
| I17 | Metrics/logs | Prometheus, Grafana, Loki (self-hosted) | → | Infra | Observability | MVP |
| I18 | Object storage | S3-compatibel (bv. Hetzner/OVH/Scaleway) | ↔ | Shared | Exports, back-ups, hashankers (object lock) | MVP |
| I19 | Wachtwoordlekken | HaveIBeenPwned (k-anonymity) | → | Identity | Breached-password check | MVP |
| I20 | Bank/IBAN | IBAN-validatie; SEPA-overschrijving via PSP | → | Payments | Refunds naar bankrekening | MVP |
| I21 | Adres/BTW-validatie | EU VIES | → | Tenancy, Billing | Btw-nummer tenant valideren | MVP |
| I22 | Tenant-systemen | Uitgaande webhooks + Integrations-API | ↔ | Webhooks, Integrations | Koppeling met CRM, eigen systemen van organisator | MVP |

## 3. PSP-abstractie

```
interface PaymentProvider {
    createCheckout(PaymentIntentDraft, IdempotencyKey): Checkout
    fetchPayment(ExternalId): PaymentStatus           // altijd gebruikt na webhook
    refund(ExternalId, Money, IdempotencyKey): RefundResult
    verifyWebhook(Request): WebhookEvent
    onboardConnectedAccount(Tenant): OnboardingLink
    fetchSettlements(Period): SettlementReport
}
```

Webhook-flow: `POST /webhooks/mollie` → signatuur/IP check → ruwe opslag in `psp_webhook_events` (dedup) → `202` snel terug → job haalt status op via `fetchPayment` → boeking via Ledger (idempotent op `external_id`).

## 4. Risico's per integratie

| Integratie | Risico | Mitigatie |
|---|---|---|
| PSP | Uitval tijdens piek | Cash/kaart-opwaardering aan POS blijft werken; statuspagina; tweede PSP als fallback (fase 2) |
| PSP | Webhook vertraagd/verloren | Periodieke polling van openstaande `payment_intents` |
| E-mail | Afleverproblemen white-label domeinen | SPF/DKIM/DMARC-verificatie vóór activatie |
| Fiscale kassa | Wettelijke non-compliance | Juridische analyse per land vóór go-live in dat land |
| Ticketing | Inconsistente data | Import naar staging-tabellen, validatie, handmatige bevestiging |
| Hardware NFC | Leverancier-lock-in DESFire-sleutels | Sleutels in eigen beheer, diversificatie per tenant |
