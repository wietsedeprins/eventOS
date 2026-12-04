# EventOS – Database

> Status: **Voorstel Sprint 0** · MariaDB 11.4 LTS · InnoDB · `utf8mb4_unicode_ci`

## 0. Naamgeving en status (bijgewerkt Sprint 1)

Vanaf Sprint 1 heet de tenant in code en database **organization**. Waar dit document nog "tenant" schrijft, geldt:

| Ontwerpnaam (Sprint 0) | Gebouwd in Sprint 1 |
|---|---|
| `tenants` | `organizations` |
| `tenant_id` | `organization_id` |
| `memberships` + `membership_roles` | `organization_user` (één organisatierol per lid via `role_id`) + `event_users` (rol per event) |
| — | `invitations` (token alleen als SHA-256-hash) |
| `roles.tenant_id` (eigen rollen) | nog niet: alleen systeemrollen (`roles.scope` = `organization` of `event`) |

**Gebouwd in Sprint 1:** `users`, `password_reset_tokens`, `personal_access_tokens`, `roles`, `permissions`, `role_permissions`, `organizations`, `organization_user`, `invitations`, `events`, `event_users`, `plans`, `subscriptions`, `audit_logs`. De rest van dit document is ontwerp voor latere sprints.

## 1. Conventies

| Onderwerp | Regel |
|---|---|
| Primaire sleutel | `id BIGINT UNSIGNED AUTO_INCREMENT` – uitsluitend intern gebruikt (joins, FK's). |
| Externe identificatie | `uuid` UUIDv7 (tijd-geordend, index-vriendelijk), `UNIQUE`, opgeslagen als native MariaDB-type `UUID` (16 bytes). Alle API's gebruiken uitsluitend `uuid`. |
| Client-gegenereerde ID's | Transacties die op een toestel ontstaan krijgen hun UUIDv7 **op het toestel** (`tx_uuid`). Die is tegelijk idempotency-sleutel. |
| Tenant-kolom | Elke tenant-gebonden tabel heeft `tenant_id BIGINT UNSIGNED NOT NULL`, geïndexeerd als eerste kolom van samengestelde indexen. |
| Samengestelde FK's | Verwijzingen tussen tenant-tabellen gebruiken `(tenant_id, x_id)` → `(tenant_id, id)`, zodat een rij nooit naar data van een andere tenant kan wijzen. |
| Geld | `amount BIGINT` (minor units, bv. eurocent), `currency CHAR(3)`. Nooit `DECIMAL`/`FLOAT` voor saldi. |
| Tijdstempels | `DATETIME(6)` in UTC: `created_at`, `updated_at`. Financiële tabellen hebben géén `updated_at`. |
| Soft deletes | Alleen voor beheerdata (`deleted_at`). **Nooit** voor financiële data. |
| Status-velden | `VARCHAR(32)` met PHP-backed enums; overgangen gevalideerd in het domein. |
| JSON | Alleen voor niet-gequeryde metadata (`metadata JSON`), met `CHECK (JSON_VALID(...))`. |
| Naamgeving | Tabellen meervoud `snake_case`; module-eigenaarschap gedocumenteerd hieronder. |
| Migraties | Per module in `src/Modules/<Module>/Database/Migrations`; expand–migrate–contract voor zero-downtime. |
| Immutable tabellen | Gemarkeerd met 🔒: de applicatie-DB-gebruiker heeft alleen `SELECT, INSERT` (geen `UPDATE`, `DELETE`). Extra triggers weigeren `UPDATE/DELETE`. |

### Databasegebruikers

| Gebruiker | Rechten | Gebruikt door |
|---|---|---|
| `eventos_app` | DML op beheertabellen; `SELECT, INSERT` op 🔒-tabellen | API, workers |
| `eventos_migrator` | DDL | Alleen tijdens deploy (migraties) |
| `eventos_readonly` | `SELECT` op replica | Reporting, support-queries |
| `eventos_backup` | `RELOAD, LOCK TABLES, REPLICATION CLIENT, …` | mariabackup |

---

## 2. Entiteiten per module

Legenda: **T** = tenant-gebonden (`tenant_id`), **G** = globaal (platform), 🔒 = append-only.

### 2.1 Shared Kernel

| Tabel | Scope | Doel | Belangrijkste kolommen |
|---|---|---|---|
| `outbox_messages` | G | Transactional outbox voor domein-events | `id, uuid, tenant_id NULL, aggregate_type, aggregate_uuid, event_type, payload JSON, created_at, dispatched_at NULL, attempts` |
| `idempotency_keys` | T/G | Idempotente verwerking van API-requests | `id, tenant_id NULL, principal_type, principal_id, key VARCHAR(255), request_hash CHAR(64), response_status, response_body MEDIUMBLOB, locked_until, created_at, expires_at` · `UNIQUE(principal_type, principal_id, key)` |
| `files` | T/G | Metadata van bestanden in object storage | `id, uuid, tenant_id NULL, disk, path, mime, size, sha256, created_at` |

### 2.2 Identity & Access

| Tabel | Scope | Doel | Belangrijkste kolommen |
|---|---|---|---|
| `users` | G | Personeelsaccounts (organisatoren én EventOS-staf) | `id, uuid, email UNIQUE, password_hash, name, locale, is_platform_staff BOOL, email_verified_at, last_login_at, status` |
| `user_mfa_methods` | G | TOTP / WebAuthn | `id, user_id, type, secret_encrypted / credential_id, public_key, label, last_used_at` |
| `visitors` | G | Bezoekersidentiteit (Visitor App) | `id, uuid, email NULL, phone NULL, name NULL, locale, auth_provider, status, created_at` |
| `visitor_devices` | G | Gebonden app-installaties, public key voor offline QR | `id, uuid, visitor_id, platform, public_key, push_token_encrypted, last_seen_at, revoked_at` |
| `roles` | T/G | Rollen (systeemrollen met `tenant_id NULL`, eigen rollen per tenant) | `id, tenant_id NULL, key, name, is_system` |
| `permissions` | G | Fijnmazige permissies (`wallet.refund`, `pos.void`, …) | `id, key UNIQUE, description` |
| `role_permissions` | — | Koppeling | `role_id, permission_id` |
| `membership_roles` | T | Rol per lidmaatschap, optioneel beperkt tot event | `tenant_id, membership_id, role_id, event_id NULL` |
| `api_keys` | T | Server-to-server keys van tenants (prefix `eos_live_` of `eos_test_`, bepaald door de omgeving) | `id, uuid, tenant_id, prefix, key_hash, scopes JSON, last_used_at, expires_at, revoked_at` |
| `personal_access_tokens` | G | Sanctum tokens (visitor & device) | Laravel-standaard + `device_binding` |
| `login_attempts` | G | Brute-force detectie | `id, identifier_hash, ip, success, created_at` |

### 2.3 Tenancy

| Tabel | Scope | Doel | Belangrijkste kolommen |
|---|---|---|---|
| `tenants` | G | Organisator (klant van EventOS) | `id, uuid, slug UNIQUE, legal_name, vat_number, country, default_currency, default_timezone, status (onboarding/active/suspended/closed), plan_id, data_region` |
| `tenant_domains` | T | Custom domeinen (white-label) | `id, tenant_id, hostname UNIQUE, type (portal/visitor/api), verification_token, verified_at, tls_status, last_dns_check_at` |
| `tenant_brandings` | T | Logo, kleuren, app-naam, e-mailafzender | `id, tenant_id, logo_file_id, primary_color, secondary_color, app_name, email_from_name, email_from_address, custom_css_allowed BOOL` |
| `tenant_settings` | T | Key-value instellingen | `tenant_id, key, value JSON` |
| `memberships` | T | Gebruiker ↔ tenant | `id, uuid, tenant_id, user_id, status, invited_by, joined_at` · `UNIQUE(tenant_id, user_id)` |
| `visitor_tenant_consents` | T | AVG-toestemming per tenant | `tenant_id, visitor_id, marketing BOOL, terms_version, granted_at, revoked_at` |

### 2.4 Events

| Tabel | Scope | Doel | Belangrijkste kolommen |
|---|---|---|---|
| `events` | T | Een event / seizoen / clubwerking | `id, uuid, tenant_id, name, slug, starts_at, ends_at, timezone, currency, status (draft/live/closed/settled)` |
| `event_settings` | T | Cashless-configuratie | `tenant_id, event_id, token_mode (currency/tokens), token_value, min_topup, max_balance, offline_limits JSON, refund_window_ends_at, refund_fee` |
| `sites` | T | Fysieke locatie | `id, uuid, tenant_id, event_id, name, address, geo` |
| `zones` | T | Zone binnen site (backstage, VIP) | `id, uuid, tenant_id, site_id, name` |
| `points_of_sale` | T | Bar, foodstand, opwaardeerpunt | `id, uuid, tenant_id, event_id, zone_id NULL, name, type (bar/food/merch/topup/mixed), menu_id, price_list_id, revenue_owner (tenant/vendor), vendor_id NULL` |

### 2.5 Catalog

| Tabel | Scope | Doel | Belangrijkste kolommen |
|---|---|---|---|
| `product_categories` | T | Groepering | `id, uuid, tenant_id, name, sort` |
| `products` | T | Verkoopbaar item | `id, uuid, tenant_id, category_id, name, sku, vat_rate_id, deposit_type_id NULL, is_active` |
| `price_lists` | T | Prijzen per event/verkooppunt/tijdslot | `id, uuid, tenant_id, event_id, name, valid_from, valid_until, version` |
| `price_list_items` | T | Prijs per product | `tenant_id, price_list_id, product_id, unit_price BIGINT` |
| `menus` | T | POS-layout | `id, uuid, tenant_id, event_id, name, version` |
| `menu_items` | T | Knop op POS-grid | `tenant_id, menu_id, product_id, position, color` |
| `vat_rates` | T | Btw-tarieven (per land, versioned) | `id, tenant_id, country, rate_bp (basispunten), valid_from, valid_until` |
| `deposit_types` | T | Statiegeld (beker, kan) | `id, uuid, tenant_id, name, amount BIGINT` |

> Prijzen, menu's en btw zijn **versioned**: een order verwijst naar de exacte `price_list.version` die het toestel gebruikte; de orderlijn kopieert prijs en btw (snapshot), zodat latere wijzigingen historiek niet beïnvloeden.

### 2.6 Devices

| Tabel | Scope | Doel | Belangrijkste kolommen |
|---|---|---|---|
| `devices` | T | POS-toestel | `id, uuid, tenant_id, name, platform, model, serial, app_version, status (pending/active/suspended/revoked), last_seen_at` |
| `device_enrollments` | T | Eenmalige enrollmentcodes | `id, tenant_id, code_hash, expires_at, used_at, device_id NULL, created_by` |
| `device_keys` | T | Publieke sleutels (ES256) per toestel | `id, tenant_id, device_id, kid, public_key, attestation JSON, created_at, revoked_at` |
| `device_assignments` | T | Toestel ↔ verkooppunt (historiek) | `tenant_id, device_id, point_of_sale_id, from, until` |
| `device_heartbeats` | T | Status/telemetrie (gepartitioneerd per maand) | `tenant_id, device_id, battery, queue_depth, last_seq, mode, reported_at` |
| `local_servers` | T | Edge-servers per event | `id, uuid, tenant_id, event_id, name, client_cert_fingerprint, status, last_seen_at` |
| `config_snapshots` | T | Ondertekende config-bundels voor toestellen | `id, uuid, tenant_id, event_id, version, sha256, signature, file_id, created_at` |

### 2.7 POS

| Tabel | Scope | Doel | Belangrijkste kolommen |
|---|---|---|---|
| `pos_operators` | T | Kassamedewerker (PIN, geen volledig account) | `id, uuid, tenant_id, event_id NULL, name, pin_hash, permissions JSON, status` |
| `shifts` | T | Sessie operator op toestel | `id, uuid, tenant_id, device_id, operator_id, point_of_sale_id, opened_at, closed_at, opening_float, counted_cash, expected_cash` |
| `cash_drawers` | T | Fysieke kaslade | `id, uuid, tenant_id, point_of_sale_id, name` |
| `cash_movements` | T 🔒 | Cash in/uit (float, afroming) | `id, uuid, tenant_id, shift_id, type, amount, reason, journal_entry_id, created_at` |
| `orders` | T 🔒 | Verkooptransactie | `id, uuid (= tx_uuid van toestel), tenant_id, event_id, point_of_sale_id, device_id, shift_id, operator_id, device_seq, total_amount, vat_amount, currency, created_at_device, received_at, kind (sale/void), voids_order_id NULL, journal_entry_id` |
| `order_lines` | T 🔒 | Lijnen (snapshot) | `tenant_id, order_id, product_id, name_snapshot, qty, unit_price, vat_rate_bp, vat_amount, deposit_amount` |
| `order_payments` | T 🔒 | Betaalwijze(n) per order | `tenant_id, order_id, method (wallet/cash/card/voucher), wallet_id NULL, wallet_media_id NULL, amount, offline_voucher_id NULL` |
| `receipts` | T | Bon / fiscale registratie | `tenant_id, order_id, number, fiscal_signature NULL, printed_at` |

> Een **void** is een nieuwe order met `kind=void` en `voids_order_id`, plus een tegenboeking in het ledger — de originele order wordt nooit gewijzigd. Of een order geannuleerd is, wordt afgeleid uit het bestaan van een void-order.

### 2.8 Wallet

| Tabel | Scope | Doel | Belangrijkste kolommen |
|---|---|---|---|
| `wallets` | T | Cashless-rekening van een bezoeker bij een tenant (optioneel per event) | `id, uuid, tenant_id, event_id NULL, visitor_id NULL (anonieme polsband mogelijk), currency, status (active/blocked/closed), ledger_account_id` |
| `wallet_media` | T | Betaaldrager | `id, uuid, tenant_id, wallet_id, type (nfc_ntag/nfc_desfire/qr/card), identifier_hash, identifier_last4, status, linked_at, unlinked_at` · `UNIQUE(tenant_id, type, identifier_hash)` |
| `wallet_balances` | T | **Projectie** van het ledger (cache, herberekenbaar) | `tenant_id, wallet_id PK, balance BIGINT, pending_offline BIGINT, last_journal_entry_id, version` |
| `wallet_blocks` | T | Blokkades (verlies, schuld, fraude) | `id, tenant_id, wallet_id / wallet_media_id, reason, created_by, created_at, lifted_at` |
| `offline_vouchers` | T | Offline bestedingsruimte voor visitor-QR | `id, uuid, tenant_id, wallet_id, visitor_device_id, cap_amount, valid_from, valid_until, signature, status, consumed_amount` |
| `topups` | T 🔒 | Opwaardering (alle kanalen) | `id, uuid, tenant_id, wallet_id, channel (online/pos_cash/pos_card/admin), amount, payment_intent_id NULL, order_id NULL, journal_entry_id, created_at` |

### 2.9 Ledger

| Tabel | Scope | Doel | Belangrijkste kolommen |
|---|---|---|---|
| `ledger_accounts` | T | Rekeningschema | `id, uuid, tenant_id, event_id NULL, code, type (asset/liability/revenue/expense/equity), subtype, owner_type, owner_id, currency, normal_side (debit/credit), status` |
| `journal_entries` | T 🔒 | Boekingsstuk | `id, uuid, tenant_id, event_id NULL, type (topup/sale/refund/void/deposit_return/fee/payout/correction/…), source_type, source_uuid UNIQUE per type, occurred_at, recorded_at, reverses_entry_id NULL, prev_hash CHAR(64), hash CHAR(64), created_by` |
| `ledger_postings` | T 🔒 | Boekingsregels (debet/credit) | `id, tenant_id, journal_entry_id, ledger_account_id, direction (D/C), amount BIGINT > 0, currency` |
| `ledger_chain_anchors` | T 🔒 | Periodieke ankers van de hash-chain | `id, tenant_id, last_journal_entry_id, hash, anchored_at, external_ref` |
| `ledger_periods` | T | Afgesloten periodes (geen boekingen meer met `occurred_at` in gesloten periode, behalve correcties) | `id, tenant_id, event_id NULL, period_start, period_end, closed_at, closed_by` |

**Invarianten (afgedwongen in code én gecontroleerd door periodieke jobs):**
1. Per `journal_entry`: `Σ debet = Σ credit` per valuta.
2. `wallet_balances.balance` = som van postings op het wallet-account.
3. Hash-chain per tenant is ononderbroken: `hash = SHA-256(prev_hash ‖ canonical(entry + postings))`.

### 2.10 Payments

| Tabel | Scope | Doel | Belangrijkste kolommen |
|---|---|---|---|
| `psp_accounts` | T | Connected account van tenant bij PSP | `id, tenant_id, provider, external_account_id, onboarding_status, capabilities JSON` |
| `payment_intents` | T | Online betaling (opwaardering) | `id, uuid, tenant_id, wallet_id, provider, external_id UNIQUE, amount, fee_amount, currency, status, idempotency_key, created_at, succeeded_at` |
| `psp_webhook_events` | G 🔒 | Ruwe inkomende webhooks | `id, provider, external_event_id UNIQUE, signature_valid, payload JSON, received_at, processed_at` |
| `refunds` | T | Terugbetaling saldo | `id, uuid, tenant_id, wallet_id, amount, fee_amount, method (psp/bank_transfer/cash), status, iban_encrypted NULL, requested_by, approved_by, journal_entry_id` |
| `chargebacks` | T | Betwiste betalingen | `id, uuid, tenant_id, payment_intent_id, amount, status, journal_entry_id` |

### 2.11 Settlement

| Tabel | Scope | Doel | Belangrijkste kolommen |
|---|---|---|---|
| `settlements` | T | Eindafrekening per event/periode | `id, uuid, tenant_id, event_id, period_start, period_end, status, gross_sales, platform_fees, refunds, breakage, net_payout` |
| `settlement_lines` | T | Detail per verkooppunt/vendor | `tenant_id, settlement_id, point_of_sale_id, vendor_id NULL, amount, fee` |
| `payouts` | T | Uitbetaling via PSP | `id, uuid, tenant_id, settlement_id NULL, provider_payout_id, amount, status, paid_at` |
| `reconciliation_runs` | T | Vergelijking PSP-rapporten ↔ ledger | `id, tenant_id, provider, period, status, mismatches_count` |
| `reconciliation_items` | T | Afwijkingen | `tenant_id, run_id, external_ref, expected, actual, resolution` |

### 2.12 Offline Sync

| Tabel | Scope | Doel | Belangrijkste kolommen |
|---|---|---|---|
| `sync_batches` | T 🔒 | Ontvangen batch | `id, uuid, tenant_id, device_id NULL, local_server_id NULL, item_count, payload_sha256, received_at, processed_at, status` |
| `offline_transactions` | T 🔒 | Ruwe ondertekende envelope per transactie | `id, tx_uuid UNIQUE, tenant_id, device_id, device_seq, prev_hash, hash, envelope JSON, signature, created_at_device, received_at, outcome (accepted/duplicate/rejected/accepted_with_conflict), order_id NULL` · `UNIQUE(device_id, device_seq)` |
| `sync_conflicts` | T | Conflicten voor opvolging | `id, uuid, tenant_id, offline_transaction_id, type (overdraft/blocked_media/sequence_gap/revoked_device/clock_skew), amount, status, resolved_by, resolution` |
| `device_sequence_cursors` | T | Laatste bevestigde seq + hash per toestel | `tenant_id, device_id PK, last_seq, last_hash, updated_at` |
| `blocklist_versions` | T | Versie-gebaseerde blocklist voor delta-sync | `tenant_id, event_id, version, wallet_media_id, action (add/remove), created_at` |

### 2.13 Reporting

| Tabel | Scope | Doel |
|---|---|---|
| `sales_aggregates_hourly` | T | Omzet/aantallen per uur × verkooppunt × product (herberekenbaar uit ledger + orders) |
| `sales_aggregates_daily` | T | Idem per dag |
| `exports` | T | Gegenereerde exports (CSV/XLSX/UBL), status, `file_id`, verloopdatum |

### 2.14 Billing (EventOS → tenant)

| Tabel | Scope | Doel |
|---|---|---|
| `plans` | G | Abonnementsformules, limieten, features |
| `subscriptions` | T | Actief plan van tenant, looptijd |
| `fee_rules` | T/G | Transactiefees (percentage in basispunten + vast bedrag), per plan of tenant-override |
| `platform_invoices` | T | Facturen aan tenants (Peppol-UBL) |
| `platform_invoice_lines` | T | Factuurlijnen |

### 2.15 Notifications, Webhooks, Audit, Integrations

| Tabel | Scope | Doel |
|---|---|---|
| `notification_templates` | T/G | Templates per kanaal/taal, tenant kan overschrijven |
| `notifications` | T | Verzonden berichten, status, provider-id |
| `webhook_endpoints` | T | URL, events, secret (versleuteld), status |
| `webhook_deliveries` | T | Pogingen, responsecode, volgende retry |
| `audit_logs` | T/G 🔒 | `id, uuid, tenant_id NULL, actor_type, actor_id, impersonator_id NULL, action, subject_type, subject_uuid, changes JSON, ip, user_agent, request_id, created_at` (gepartitioneerd per maand) |
| `integration_connections` | T | Gekoppelde externe systemen, credentials versleuteld |
| `integration_jobs` | T | Import/export-runs |
| `external_references` | T | Mapping intern `uuid` ↔ extern ID per integratie |

---

## 3. ER-overzicht (kern)

```mermaid
erDiagram
    TENANTS ||--o{ MEMBERSHIPS : has
    USERS ||--o{ MEMBERSHIPS : has
    TENANTS ||--o{ EVENTS : organizes
    EVENTS ||--o{ POINTS_OF_SALE : has
    EVENTS ||--o{ LOCAL_SERVERS : uses
    POINTS_OF_SALE ||--o{ DEVICE_ASSIGNMENTS : has
    DEVICES ||--o{ DEVICE_ASSIGNMENTS : has
    DEVICES ||--o{ DEVICE_KEYS : has
    DEVICES ||--o{ OFFLINE_TRANSACTIONS : signs
    OFFLINE_TRANSACTIONS ||--o| ORDERS : becomes
    ORDERS ||--|{ ORDER_LINES : contains
    ORDERS ||--|{ ORDER_PAYMENTS : paid_by
    VISITORS ||--o{ WALLETS : owns
    WALLETS ||--o{ WALLET_MEDIA : identified_by
    WALLETS ||--|| WALLET_BALANCES : projects
    WALLETS ||--|| LEDGER_ACCOUNTS : backed_by
    JOURNAL_ENTRIES ||--|{ LEDGER_POSTINGS : contains
    LEDGER_ACCOUNTS ||--o{ LEDGER_POSTINGS : receives
    ORDERS ||--|| JOURNAL_ENTRIES : posts
    TOPUPS ||--|| JOURNAL_ENTRIES : posts
    PAYMENT_INTENTS ||--o| TOPUPS : funds
    REFUNDS ||--|| JOURNAL_ENTRIES : posts
    EVENTS ||--o{ SETTLEMENTS : settled_in
```

---

## 4. Prestaties en schaal

- **Hot path** (saldo-autorisatie): `wallet_balances` per `wallet_id` met `SELECT … FOR UPDATE`; korte transacties, geen externe calls binnen de transactie.
- **Partitionering** (RANGE op maand): `ledger_postings`, `journal_entries`, `offline_transactions`, `audit_logs`, `device_heartbeats`. Partitionering op `created_at` vereist dat de partitiekolom in de PK zit → PK `(id, created_month)`; uitgewerkt in Sprint 1.
- **Read replica** voor rapportage en Organizer-dashboards; financiële autorisaties altijd op primary.
- **Redis**: cache (config, permissies), rate limiting, Horizon-queues, distributed locks (alleen als aanvulling, nooit als enige bescherming voor saldi).
- **Retentie**: financiële data minimaal 7 jaar (BE/NL fiscale bewaarplicht; per land te bevestigen), heartbeats 90 dagen, logs 30–90 dagen, persoonsgegevens van bezoekers geanonimiseerd na einde refund-periode + wettelijke termijn.

---

## 5. Gescheiden omgevingen

Test en productie gebruiken **fysiek gescheiden** MariaDB-instanties, gebruikers en encryptiesleutels. Er is geen gedeelde database met een `environment`-kolom. Productiedata wordt nooit naar test gekopieerd zonder anonimisatie (`infra/scripts/anonymize` in een latere sprint).
