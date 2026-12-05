# EventOS – Architectuur

> Status: **Voorstel Sprint 0 – ter goedkeuring**
> Versie: 0.1 · Datum: 2026-12-04

Dit document is het centrale architectuurdocument van EventOS. De detaildocumenten staan in `docs/`:

| Document | Inhoud |
|---|---|
| [ARCHITECTURE.md](ARCHITECTURE.md) | Dit document: context, applicaties, modules, overzichten |
| [DATABASE.md](DATABASE.md) | Datamodel, conventies, alle entiteiten |
| [API.md](API.md) | API-grenzen, versiebeheer, idempotency, authenticatie |
| [SECURITY.md](SECURITY.md) | Dreigingsmodel, maatregelen, kritieke risico's |
| [OFFLINE-PROTOCOL.md](OFFLINE-PROTOCOL.md) | Offline-first POS, synchronisatie, conflictafhandeling |
| [FINANCIAL-ARCHITECTURE.md](FINANCIAL-ARCHITECTURE.md) | Immutable ledger, geldstromen, reconciliatie |
| [MULTI-TENANCY.md](MULTI-TENANCY.md) | Tenant-isolatie, white-label, hiërarchie |
| [DEPLOYMENT.md](DEPLOYMENT.md) | Omgevingen, infrastructuur, CI/CD, back-ups |
| [MODULE-DEPENDENCIES.md](MODULE-DEPENDENCIES.md) | Afhankelijkhedendiagram van alle modules |
| [INTEGRATIONS.md](INTEGRATIONS.md) | Externe integraties |
| [adr/](adr/) | Architecture Decision Records |

---

## 1. Context en doelen

EventOS is een commercieel multi-tenant SaaS-platform voor festivals, sportclubs, verenigingen en evenementen. Kernfunctionaliteit:

- **Cashless wallets** – bezoekers laden saldo op (online, aan de kassa, via app) en betalen met NFC-polsband, kaart of QR.
- **POS** – kassa's voor bars, foodstands, merchandise, opwaardeerpunten, inclusief statiegeld (bekers).
- **Native apps** – een bezoekersapp en een POS-app.
- **Offline betalingen** – verkoop gaat door als internet of zelfs het lokale netwerk wegvalt.
- **White-label** – organisatoren kunnen het platform onder eigen merk aanbieden.

### Kwaliteitsdoelen (in volgorde van prioriteit)

1. **Financiële correctheid** – geen geld verdwijnt of ontstaat; elke cent is herleidbaar.
2. **Beschikbaarheid aan de kassa** – een bar mag nooit stilvallen door netwerkproblemen.
3. **Tenant-isolatie en beveiliging** – data van organisator A is nooit zichtbaar voor B.
4. **Eenvoud van beheer** – een klein team moet het platform kunnen draaien (vandaar: modulaire monolith, geen microservices).
5. **Uitbreidbaarheid** – modules kunnen later losgetrokken worden als dat nodig blijkt.

### Piekbelasting (ontwerpaannames, te valideren)

| Parameter | Aanname MVP | Ontwerpdoel |
|---|---|---|
| Bezoekers per event | 25.000 | 100.000 |
| Gelijktijdige POS-toestellen per event | 150 | 600 |
| Transacties per minuut (piek, één event) | 3.000 | 12.000 |
| Gelijktijdige events op platform | 20 | 200 |
| Max. offline duur POS | 12 uur | 24 uur |

---

## 2. Applicaties

| # | Applicatie | Map | Technologie | Gebruikers | Draait waar |
|---|---|---|---|---|---|
| 1 | **Backend API** | `apps/backend` | Laravel 12, PHP 8.4, MariaDB 11, Redis 7 | Alle clients | Cloud (VPS, Docker) |
| 2 | **Organizer Portal** | `apps/organizer-portal` | Vue 3, TypeScript, Tailwind, Vite | Organisatoren, stand-managers, boekhouders | Browser (statisch via Nginx/CDN) |
| 3 | **Platform Admin** | `apps/platform-admin` | Vue 3, TypeScript, Tailwind, Vite | EventOS-medewerkers (support, finance, ops) | Browser, afgeschermd (IP-allowlist + MFA) |
| 4 | **Visitor App** | `apps/visitor-app` | Flutter, Dart, SQLite | Bezoekers | iOS / Android (generiek + white-label flavors) |
| 5 | **POS App** | `apps/pos-app` | Flutter, Dart, SQLite (SQLCipher) | Kassamedewerkers, opwaardeerders | Android-POS-toestellen (NFC, printer), tablets |
| 6 | **Local Server** | `apps/local-server` | Dart (server, `shelf`), SQLite/WAL | Geen eindgebruikers; POS-toestellen op site | On-site mini-PC / edge-box in het event-LAN |

### 2.1 Backend API
Centrale bron van waarheid. Bevat alle domeinlogica, het ledger, de tenant-administratie en de integraties. Gebouwd als **modulaire monolith** (zie §3). Eén codebase, één deploybare eenheid, met meerdere procestypes:

- `api` – PHP-FPM achter Nginx, bedient REST API (`/api/v1/...`).
- `worker` – Laravel Horizon queue-workers (webhooks, notificaties, PSP-afhandeling, sync-verwerking).
- `scheduler` – periodieke jobs (reconciliatie, rapportage-aggregatie, voucher-expiratie).
- `sync-ingest` – aparte queue/worker-pool met hoge prioriteit voor offline-transactiebatches.

### 2.2 Organizer Portal
SPA voor tenants: events aanmaken, catalogus en prijzen, POS-punten en toestellen, medewerkers, wallets opzoeken, terugbetalingen, rapportage, exports, branding/white-label instellingen.

### 2.3 Platform Admin
Aparte SPA (aparte build, aparte host, aparte authenticatie-guard) voor EventOS zelf: tenants onboarden, plannen en facturatie, support (met gelogde *impersonation*), incidentbeheer, ledger-audit, feature flags, risicomonitoring. Bewust **gescheiden** van het portal om privilege-escalatie via gedeelde code/sessies te voorkomen.

### 2.4 Visitor App
Account, wallet(s) per organisator, saldo, opwaarderen via PSP (iDEAL/Bancontact/Apple Pay/Google Pay/kaart), polsband koppelen, transactiehistoriek, terugbetaling aanvragen, offline betaal-QR (zie OFFLINE-PROTOCOL.md), eventinformatie. Ondersteunt white-label builds (Flutter flavors) met tenant-specifieke branding.

### 2.5 POS App
Offline-first kassa: productgrid, NFC-polsband lezen, QR scannen, opwaarderen (cash/kaart), statiegeld, bonnen printen, shift- en kaslade-beheer, operator-PIN. Alle transacties worden eerst lokaal (SQLite, versleuteld) gecommit en ondertekend, daarna gesynchroniseerd.

### 2.6 Local Server
Edge-server op de eventlocatie. Doel: het event blijft volledig functioneren (incl. saldocontrole over toestellen heen) als de internetverbinding wegvalt.

- Ontvangt en bevestigt transacties van POS-toestellen in het LAN.
- Autoriseert walletbetalingen **alleen** tegen vooraf door de cloud gereserveerde en ondertekende allocaties (geen schaduwsaldo, geen fallback) → [ADR-0007](adr/0007-offline-payments-only-against-reserved-allocations.md).
- Forward (store-and-forward) naar de cloud zodra verbinding er is.
- Distribueert configuratie (catalogus, prijzen, operators) naar toestellen.
- Uitsluitend **uitgaande** verbinding naar de cloud (mTLS); geen inkomende poorten vanaf internet.

**Keuze Dart i.p.v. PHP:** het offline protocol (envelopes, handtekeningen, hash-chains, SQLite-schema) wordt dan één keer geschreven in `packages/dart-offline` en gedeeld met de POS App. De Local Server compileert naar één native binary (`dart compile exe`), draait op kleine hardware en heeft geen PHP-runtime nodig. De Local Server is **nooit** de financiële bron van waarheid; dat blijft het cloud-ledger. → zie [ADR-0003](adr/0003-local-server-in-dart.md).

---

## 3. Backend: modulaire monolith

### 3.1 Principes

- Elke module heeft een **publieke API** (PHP-interfaces + DTO's in `Contracts/`) en **domein-events**. Andere modules gebruiken uitsluitend die publieke API.
- **Geen** directe toegang tot tabellen van een andere module (geen cross-module Eloquent-relaties of joins in schrijfpaden). Lezende rapportage gebruikt eigen read models.
- Module-grenzen worden **afgedwongen in CI** met `deptrac` (architectuurregels) en `PHPStan` (level max).
- Asynchrone communicatie via een **transactional outbox** (`outbox_messages`) → queue, zodat een domein-event nooit verloren gaat of dubbel verwerkt wordt zonder dat de schrijvende transactie geslaagd is.
- Financiële modules (`Ledger`, `Wallet`, `Payments`, `Settlement`) zijn **synchroon en transactioneel** binnen één MariaDB-transactie waar consistentie vereist is.

### 3.2 Mapstructuur backend (voorstel)

```
apps/backend/
├── app/                      # Laravel bootstrap, providers, minimale glue
├── src/
│   ├── Shared/               # Kernel: Money, Uuid, Clock, TenantContext, Outbox, Idempotency
│   └── Modules/
│       └── <Module>/
│           ├── Contracts/    # Publieke interfaces + DTO's (enige toegestane import voor andere modules)
│           ├── Domain/       # Entities, value objects, domeinregels, domein-events
│           ├── Application/  # Use cases / commands / queries
│           ├── Infrastructure/ # Eloquent-modellen, repositories, externe adapters
│           ├── Http/         # Controllers, requests, resources, routes per API-grens
│           ├── Database/     # Migrations, factories, seeders
│           └── Tests/
├── config/
├── routes/                   # Laadt routes per module en per API-grens
└── tests/                    # Architectuur- en integratietests over modules heen
```

### 3.3 Modules

| # | Module | Verantwoordelijkheid | Belangrijkste entiteiten |
|---|---|---|---|
| M0 | **Shared Kernel** | Money (integer minor units), UUIDv7, Clock, TenantContext, Outbox, Idempotency, Problem-details | `outbox_messages`, `idempotency_keys` |
| M1 | **Identity & Access** | Authenticatie, MFA, sessies/tokens, rollen & permissies, API-keys | `users`, `visitors`, `roles`, `permissions`, `api_keys` |
| M2 | **Tenancy** | Tenants, lidmaatschappen, domeinen, branding, white-label, instellingen | `tenants`, `tenant_domains`, `tenant_brandings`, `memberships` |
| M3 | **Events** | Events, locaties, zones, verkooppunten, eventinstellingen | `events`, `sites`, `zones`, `points_of_sale` |
| M4 | **Catalog** | Producten, categorieën, prijslijsten, menu-layouts, btw, statiegeld | `products`, `price_lists`, `menus`, `vat_rates`, `deposit_types` |
| M5 | **Devices** | Toestelregistratie, enrollment, sleutels, toewijzing, configuratie, heartbeats, Local Servers | `devices`, `device_keys`, `device_enrollments`, `local_servers` |
| M6 | **POS** | Orders, orderlijnen, operators, shifts, kaslades, bonnen, voids | `orders`, `order_lines`, `pos_operators`, `shifts`, `cash_movements` |
| M7 | **Wallet** | Wallets, betaalmedia (polsband/kaart/QR), saldo-projecties, blokkades, offline-vouchers | `wallets`, `wallet_media`, `wallet_balances`, `offline_vouchers` |
| M8 | **Ledger** | Dubbel boekhouden, immutable journaal, rekeningschema, hash-chain, periode-afsluiting | `ledger_accounts`, `journal_entries`, `ledger_postings` |
| M9 | **Payments** | PSP-integratie, opwaarderingen online, terugbetalingen, chargebacks, connected accounts | `payment_intents`, `refunds`, `psp_accounts`, `psp_webhook_events` |
| M10 | **Settlement** | Eventafrekening, uitbetalingen aan organisatoren, platformfees, breakage, reconciliatie | `settlements`, `payouts`, `reconciliation_runs` |
| M11 | **Offline Sync** | Ontvangst offline-batches, validatie, deduplicatie, conflictafhandeling, config-distributie | `sync_batches`, `offline_transactions`, `sync_conflicts` |
| M12 | **Reporting** | Read models, dashboards, exports (CSV/XLSX/boekhouding) | `sales_aggregates_*`, `exports` |
| M13 | **Billing** | Platformabonnementen en facturen van EventOS aan tenants | `plans`, `subscriptions`, `platform_invoices`, `fee_rules` |
| M14 | **Notifications** | E-mail, push, SMS, templates per tenant (white-label) | `notification_templates`, `notifications` |
| M15 | **Webhooks** | Uitgaande webhooks naar tenant-systemen | `webhook_endpoints`, `webhook_deliveries` |
| M16 | **Audit** | Onwijzigbare audit trail van gebruikers- en beheeracties | `audit_logs` |
| M17 | **Integrations** | Adapters voor ticketing, boekhouding, fiscale kassa's (anti-corruption layer) | `integration_connections`, `integration_jobs` |

> **Buiten MVP** (bewust niet opgenomen): toegangscontrole/ticketing als eigen module, loyalty, voorraadbeheer, personeelsplanning. Ticketing wordt via `Integrations` gekoppeld.

Het volledige afhankelijkhedendiagram staat in [MODULE-DEPENDENCIES.md](MODULE-DEPENDENCIES.md).

---

## 4. Systeemcontext (C4 niveau 1–2)

```mermaid
flowchart LR
    subgraph Clients
        OP[Organizer Portal<br/>Vue 3]
        PA[Platform Admin<br/>Vue 3]
        VA[Visitor App<br/>Flutter]
    end

    subgraph Site["Eventlocatie (LAN)"]
        POS1[POS App]
        POS2[POS App]
        LS[Local Server<br/>Dart]
        POS1 <-->|LAN / mTLS| LS
        POS2 <-->|LAN / mTLS| LS
    end

    subgraph Cloud["EventOS Cloud (EU)"]
        NG[Nginx]
        API[Backend API<br/>Laravel modular monolith]
        WK[Workers / Horizon]
        DB[(MariaDB<br/>primary + replica)]
        RD[(Redis)]
        S3[(Object storage)]
        NG --> API
        API --> DB
        API --> RD
        WK --> DB
        WK --> RD
        WK --> S3
    end

    OP -->|HTTPS /api/v1/organizer| NG
    PA -->|HTTPS /api/v1/admin| NG
    VA -->|HTTPS /api/v1/visitor| NG
    LS -->|mTLS /api/v1/sync| NG
    POS1 -.->|fallback direct<br/>/api/v1/device| NG

    PSP[PSP<br/>Mollie / Stripe / Adyen] <-->|API + webhooks| NG
    WK --> MAIL[E-mail / SMS / Push]
    WK --> EXT[Ticketing / Boekhouding<br/>Fiscale systemen]
```

---

## 5. Overzichten

### 5.1 Alle applicaties
Zie §2.

### 5.2 Alle modules
Zie §3.3 en [MODULE-DEPENDENCIES.md](MODULE-DEPENDENCIES.md).

### 5.3 Alle database-entiteiten (samenvatting)

| Module | Entiteiten |
|---|---|
| Shared | `outbox_messages`, `idempotency_keys`, `files` |
| Identity | `users`, `user_mfa_methods`, `visitors`, `visitor_devices`, `roles`, `permissions`, `role_permissions`, `api_keys`, `personal_access_tokens`, `password_reset_tokens`, `login_attempts` |
| Tenancy | `organizations` (= tenant), `organization_user` (lidmaatschap), `invitations`, `tenant_domains`, `tenant_brandings`, `tenant_settings`, `visitor_tenant_consents` |
| Events | `events`, `event_users`, `event_settings`, `sites`, `zones`, `points_of_sale` |
| Catalog | `product_categories`, `products`, `price_lists`, `price_list_items`, `menus`, `menu_items`, `vat_rates`, `deposit_types` |
| Devices | `devices`, `device_enrollments`, `device_keys`, `device_assignments`, `device_heartbeats`, `local_servers`, `config_snapshots` |
| POS | `pos_operators`, `shifts`, `cash_drawers`, `cash_movements`, `orders`, `order_lines`, `order_payments`, `receipts` |
| Wallet | `wallets`, `wallet_media`, `wallet_balances`, `wallet_blocks`, `offline_vouchers`, `topups` |
| Ledger | `ledger_accounts`, `journal_entries`, `ledger_postings`, `ledger_chain_anchors`, `ledger_periods` |
| Payments | `psp_accounts`, `payment_intents`, `psp_webhook_events`, `refunds`, `chargebacks` |
| Settlement | `settlements`, `settlement_lines`, `payouts`, `reconciliation_runs`, `reconciliation_items` |
| Offline Sync | `sync_batches`, `offline_transactions`, `sync_conflicts`, `device_sequence_cursors`, `blocklist_versions` |
| Reporting | `sales_aggregates_hourly`, `sales_aggregates_daily`, `exports` |
| Billing | `plans`, `subscriptions`, `fee_rules`, `platform_invoices`, `platform_invoice_lines` |
| Notifications | `notification_templates`, `notifications` |
| Webhooks | `webhook_endpoints`, `webhook_deliveries` |
| Audit | `audit_logs` |
| Integrations | `integration_connections`, `integration_jobs`, `external_references` |

Volledige beschrijving: [DATABASE.md](DATABASE.md).

### 5.4 Alle API-grenzen

| Grens | Prefix | Clients | Authenticatie |
|---|---|---|---|
| Public | `/api/v1/public` | Iedereen | Geen (rate-limited) |
| Visitor | `/api/v1/visitor` | Visitor App | Sanctum bearer token + device binding |
| Organizer | `/api/v1/organizer` | Organizer Portal | Sanctum SPA-cookie + MFA, tenant-scoped |
| Admin | `/api/v1/admin` | Platform Admin | Aparte guard, verplichte MFA (WebAuthn), IP-allowlist |
| Device | `/api/v1/device` | POS App (direct), Local Server | Device-token + request-signatuur (ES256) |
| Sync | `/api/v1/sync` | Local Server, POS App | mTLS (Local Server) / device-signatuur |
| Integrations | `/api/v1/integrations` | Tenant-systemen (server-to-server) | Tenant API-key (`eos_live_…` / `eos_test_…`), scopes |
| Inbound webhooks | `/webhooks/{provider}` | PSP's, ticketing | Signatuurverificatie per provider |
| Local (LAN) | `http(s)://<local-server>/local/v1` | POS App op site | Device-certificaat (mTLS, site-CA) |

Details: [API.md](API.md).

### 5.5 Alle externe integraties (samenvatting)

| Categorie | Integratie | MVP? |
|---|---|---|
| Betalingen online (PSP) | Mollie (aanbevolen voor Benelux) / Stripe / Adyen, via platform-/connect-model | ✅ |
| Wallets | Apple Pay, Google Pay (via PSP) | ✅ |
| Kaartbetaling aan POS | PSP-terminal (bv. Mollie/Adyen/SumUp Tap-to-Pay) | ⏳ fase 2 |
| E-mail | Transactioneel (Postmark / Mailgun / SES-EU) | ✅ |
| Push | FCM, APNs | ✅ |
| SMS | MessageBird/Bird of Twilio | ⏳ |
| Ticketing | CSV-import + webhooks; adapters per platform | ⏳ |
| Boekhouding | CSV/UBL-export; later Exact Online, Yuki, Xero | ✅ export |
| E-facturatie | Peppol (platformfacturen aan tenants) | ✅ |
| Fiscale kassa | Land-specifiek (BE: GKS/FDM, DE: TSE, FR: NF525) – compliance-analyse | ⚠️ analyse |
| Hardware | NFC-polsbanden (NTAG / DESFire EV3), ESC/POS-printers, Android POS (bv. Sunmi) | ✅ |
| Observability | Sentry, Prometheus/Grafana, Loki, uptime-monitoring | ✅ |
| Sociale login | Sign in with Apple, Google | ✅ visitor |

Details: [INTEGRATIONS.md](INTEGRATIONS.md).

### 5.6 Alle kritieke beveiligingsrisico's (samenvatting)

| # | Risico | Impact | Kernmaatregel |
|---|---|---|---|
| R1 | Tenant-datalek (IDOR, ontbrekende scope) | Kritiek | Verplichte `TenantContext`, global scopes, samengestelde FK's met `tenant_id`, isolatietests in CI |
| R2 | Dubbele besteding offline | Hoog | Vooraf gereserveerde allocaties per Local Server, geserialiseerde autorisatie, limieten per wallet/terminal/tijd, idempotentie op `tx` (ADR-0007) |
| R3 | Manipulatie van het ledger | Kritiek | Append-only, DB-rechten zonder UPDATE/DELETE, hash-chain, dagelijkse ankers extern |
| R4 | Gestolen/vervalst POS-toestel | Hoog | Hardware-sleutels, enrollment, revocatie, per-transactie handtekening, MDM |
| R5 | Klonen van polsbanden (NFC UID) | Hoog | DESFire EV3 met AES-authenticatie (fase 2), limieten op UID-only media |
| R6 | Replay / dubbele verwerking | Hoog | UUID + idempotency-keys, device-sequence + hash-chain |
| R7 | Race conditions op saldo | Kritiek | Rij-locks (`SELECT … FOR UPDATE`), één schrijfpad via Ledger, invarianten-checks |
| R8 | Vervalste PSP-webhooks | Kritiek | Signatuurverificatie, status altijd opnieuw opvragen bij PSP |
| R9 | Interne fraude (refunds, voids, cash) | Hoog | Vier-ogen, permissies, audit, anomaliedetectie, shift-afsluiting |
| R10 | Account takeover (organisator/admin) | Kritiek | MFA (WebAuthn), sessiebeheer, anomaliedetectie, admin IP-allowlist |
| R11 | Misbruik admin-impersonation | Hoog | Expliciete reden, tijdslimiet, read-only standaard, audit + melding aan tenant |
| R12 | Lekken van secrets / API-keys | Hoog | Secret-manager, key-prefixen, scanning (gitleaks), rotatie |
| R13 | Verwisseling test/productie | Hoog | Fysiek gescheiden omgevingen, verschillende sleutels en key-prefixen |
| R14 | Compromittering Local Server | Hoog | Geen financiële autoriteit, ondertekende transacties, mTLS, disk-encryptie |
| R15 | Klokmanipulatie op offline toestellen | Middel | Monotone teller, server-offset, maximale offline-duur |
| R16 | DDoS / overbelasting bij piek | Hoog | Rate limiting, queue-isolatie, offline-first fallback |
| R17 | Supply-chain (dependencies) | Hoog | Lockfiles, Dependabot, SCA, ondertekende images |
| R18 | White-label domain takeover | Middel | Domeinverificatie, periodieke DNS-check, automatisch intrekken |
| R19 | AVG/GDPR-overtreding | Hoog | Dataminimalisatie, EU-hosting, verwerkersovereenkomsten, retentiebeleid |
| R20 | Regelgeving e-geld (PSD2/EMD2) | Kritiek (juridisch) | Gelden via PSP-platformmodel; closed-loop; juridisch advies |

Details: [SECURITY.md](SECURITY.md).

---

## 6. Architectuurbeslissingen (samenvatting)

| ADR | Beslissing | Status |
|---|---|---|
| [0001](adr/0001-modular-monolith.md) | Modulaire monolith in Laravel, geen microservices | Voorgesteld |
| [0002](adr/0002-shared-schema-multitenancy.md) | Shared database, shared schema, `tenant_id`-kolom | Voorgesteld |
| [0003](adr/0003-local-server-in-dart.md) | Local Server in Dart, gedeeld offline-pakket met POS | Voorgesteld |
| [0004](adr/0004-double-entry-immutable-ledger.md) | Dubbel boekhouden, append-only ledger met hash-chain | Voorgesteld |
| [0005](adr/0005-funds-via-psp-platform-model.md) | Gelden lopen via PSP-platformmodel (EventOS houdt geen klantgeld) | Voorgesteld |
| [0006](adr/0006-monorepo.md) | Eén monorepo met pnpm-workspaces, Melos en Composer | Voorgesteld |

---

## 7. Repositorystructuur

```
eventOS/
├── apps/
│   ├── backend/            # Laravel API – modulaire monolith
│   ├── organizer-portal/   # Vue 3 + TS + Tailwind SPA
│   ├── platform-admin/     # Vue 3 + TS + Tailwind SPA (afgeschermd)
│   ├── visitor-app/        # Flutter (iOS/Android), white-label flavors
│   ├── pos-app/            # Flutter (Android-first), offline-first
│   └── local-server/       # Dart edge-server voor eventlocaties
├── packages/
│   ├── api-contracts/      # OpenAPI 3.1 specs (bron van waarheid) + gegenereerde clients
│   ├── web-core/           # Gedeelde TS: API-client, auth, i18n, money-formatting
│   ├── web-ui/             # Gedeelde Vue-componenten + Tailwind-preset (themable)
│   ├── dart-core/          # Gedeelde Dart: modellen, Money, API-client
│   └── dart-offline/       # Offline protocol: envelopes, crypto, hash-chain, SQLite, sync-engine
├── infra/
│   ├── docker/             # Dockerfiles per procestype
│   ├── nginx/              # Nginx-configuratie (TLS, routing, rate limits)
│   ├── compose/            # docker-compose voor dev / test / prod
│   └── scripts/            # Deploy-, backup- en restore-scripts
├── docs/                   # Architectuurdocumentatie + ADR's
└── .github/workflows/      # CI/CD
```

Tooling (in Sprint 1 op te zetten): `pnpm` workspaces (TS), `melos` (Dart), `composer` (PHP), GitHub Actions met path-filters zodat enkel gewijzigde apps gebouwd worden.

---

## 8. Cross-cutting concerns

| Thema | Aanpak |
|---|---|
| Identificatie | Interne PK `BIGINT`; extern uitsluitend **UUIDv7** (`uuid`). Nooit interne ID's in API's. |
| Geld | Integer minor units (`BIGINT`), ISO 4217-valuta per event. Nooit floats. |
| Tijd | Opslag UTC, `DATETIME(6)`; tijdzone per event voor weergave en rapportage. |
| Idempotency | `Idempotency-Key` verplicht op alle financiële POST's; offline transacties gebruiken hun `tx_uuid`. |
| Versiebeheer | URL-major (`/api/v1`), additieve wijzigingen binnen major, deprecation-headers, OpenAPI als contract. |
| i18n | NL, FR, EN, DE vanaf start; tenant kan teksten overschrijven. |
| Observability | Gestructureerde JSON-logs met `request_id`, `tenant_id`, `device_id`; OpenTelemetry-traces; Sentry. |
| Feature flags | Per tenant en per omgeving (tabel + Redis-cache); geen code-branches per klant. |
| Testen | Pest (PHP), Vitest + Playwright (web), Flutter test + integration_test; contracttests tegen OpenAPI; property-based tests op ledger-invarianten. |

---

## 9. Sprintstatus

**Sprint 1 (multi-tenant foundation) – opgeleverd:** zie [apps/backend/README.md](../apps/backend/README.md). Tenant heet in code `organization`.

### Oorspronkelijk voorstel Sprint 1

1. Monorepo-tooling, CI-pipelines, lint/static-analysis, Docker dev-omgeving.
2. Backend-skelet: Shared Kernel, module-structuur, deptrac-regels.
3. Modules Identity, Tenancy (incl. `TenantContext` en isolatietests).
4. Ledger-kern met invariant-tests (nog zonder UI).
5. OpenAPI-skelet voor `organizer` en `device` grenzen.

---

## 10. Open beslissingen (input gevraagd)

1. **PSP-keuze** – Mollie (sterk in BE/NL, Bancontact/iDEAL, Mollie Connect) vs Stripe Connect vs Adyen for Platforms. Aanbeveling: **Mollie** voor MVP, PSP-abstractie zodat Stripe/Adyen later kan.
2. **Bezoekersidentiteit** – één globaal EventOS-account over tenants heen (handig, één app) vs. account per tenant (sterker voor white-label). Aanbeveling: **globale identiteit, tenant-specifieke wallets en toestemming**.
3. **Polsbandtechnologie** – MVP met NTAG (UID, goedkoop) + online/local-autorisatie; fase 2 DESFire EV3. Akkoord?
4. **Fiscale kassaverplichtingen** – in welke landen starten we? (BE vereist mogelijk GKS/FDM voor horeca-activiteit.) Dit heeft directe impact op POS-architectuur.
5. **Hosting** – welke VPS-provider (EU)? Aanbeveling: Hetzner of OVH (EU-datacenters), managed backups buiten dezelfde provider.
6. **Juridische structuur gelden** – bevestiging dat EventOS geen klantgeld houdt (ADR-0005).
