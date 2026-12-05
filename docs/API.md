# EventOS – API

> Status: **Voorstel Sprint 0** · REST/JSON · OpenAPI 3.1 is het contract (`packages/api-contracts`)

> **Sprint 1:** de grenzen *auth*, *me*, *organizer* en *admin* zijn gebouwd. Overzicht van de effectieve endpoints: [apps/backend/README.md](../apps/backend/README.md#endpoints-v1).

> **Sprint 2:** de Vue-SPA's (Organizer Portal, Platform Admin) gebruiken een **SPA-sessie** (Sanctum stateful: HttpOnly-cookie + CSRF via `/sanctum/csrf-cookie` en `X-XSRF-TOKEN`). Andere clients blijven bearer tokens gebruiken. Nieuw: `GET /platform`, `organizations/{org}/dashboard`, `…/branding` (+ `branding/logo`), eventlocatie en `abilities` op eventdetail, en in de admin-grens `stats`, `settings`, `events`, `subscriptions`.

> **Sprint 3:** de grenzen **public** en **visitor** zijn gebouwd voor de Flutter-bezoekersapp. Bezoekers hebben een eigen identiteit (`visitors`), een access token van 15 minuten per toestel en een roterende refresh token (60 dagen; hergebruik van een oude refresh token meldt het hele toestel af). Visitor- en user-tokens zijn wederzijds onbruikbaar op elkaars grens. Walletsaldi worden als **Ed25519-ondertekende snapshot** meegestuurd (`GET /public/keys`), zodat de app offline het laatst bekende saldo kan tonen zonder het te kunnen wijzigen. Opwaarderen wordt enkel *voorbereid* (`Idempotency-Key` verplicht); betalen via een PSP volgt later. Zie [apps/backend/README.md](../apps/backend/README.md#bezoekersapp-v1) en [apps/visitor-app/README.md](../apps/visitor-app/README.md).

## 1. Principes

- **Contract-first**: elke grens heeft een OpenAPI-spec in `packages/api-contracts/<grens>.yaml`. Clients (TS en Dart) worden gegenereerd; de backend wordt in CI getest tegen de spec.
- **Resource-georiënteerd**, JSON, `snake_case` velden, ISO 8601 (UTC, met `Z`) voor tijden.
- **Externe ID's zijn altijd UUIDv7** (`"id": "0193a5c2-…"`). Interne numerieke ID's verlaten de backend nooit.
- **Geld** als object: `{"amount": 1250, "currency": "EUR"}` (minor units, integer).
- **Fouten** volgens RFC 9457 (`application/problem+json`) met stabiele `type`-URI's en `code`.
- **Tenant-context** wordt bepaald door de authenticatie (token/lidmaatschap) en het pad; nooit door een vrij te kiezen header of body-veld.

## 2. API-grenzen

| Grens | Prefix | Clients | Authenticatie | Host |
|---|---|---|---|---|
| Public | `/api/v1/public` | Iedereen (app-bootstrap, branding, eventinfo) | Geen; rate-limited | `api.<domein>` |
| Visitor | `/api/v1/visitor` | Visitor App | Sanctum bearer token, gebonden aan `visitor_device` | `api.<domein>` |
| Organizer | `/api/v1/organizations/{organization}` | Organizer Portal | SPA-sessie (HttpOnly-cookie + CSRF, Sprint 2) of Sanctum bearer token; MFA gepland; lidmaatschap + permissies | `api.<domein>` of white-label host |
| Admin | `/api/v1/admin` | Platform Admin | Sprint 2: SPA-sessie + middleware `platform.admin` (404 voor niet-beheerders) + IP-allowlist. Gepland: aparte guard `platform`, WebAuthn verplicht | `admin-api.<domein>` (aparte vhost) |
| Device | `/api/v1/device` | POS App (direct online), Local Server | Device access token + per-request ES256-signatuur | `device.<domein>` |
| Sync | `/api/v1/sync` | Local Server (mTLS), POS App (signatuur) | mTLS-clientcertificaat of device-signatuur | `device.<domein>` |
| Integrations | `/api/v1/integrations` | Tenant back-ends | API-key met scopes | `api.<domein>` |
| Inbound webhooks | `/api/v1/webhooks/payments/{provider}` (Sprint 4) | PSP's | Provider-signatuur (sandbox: HMAC-SHA256 + tijdstempel); geen token | `api.<domein>` (later `hooks.<domein>`) |
| Local (LAN) | `/local/v1` | POS App op site | mTLS met site-CA (uitgegeven bij event-provisioning) | Local Server |

Elke grens heeft eigen **route-bestanden, middleware-stack, rate limits en OpenAPI-spec**. Een controller hoort bij precies één grens. De backend-module `Http/` bevat submappen per grens (`Http/Organizer`, `Http/Device`, …).

### 2.1 Belangrijkste resources per grens (MVP)

**Public**
- `GET /public/tenants/{slug}/branding` – white-label configuratie
- `GET /public/events/{event}` – publieke eventinfo
- `GET /public/app-config?host=…` – bootstrap voor white-label apps

**Visitor**
- `POST /visitor/auth/{otp|apple|google}` · `POST /visitor/auth/refresh` · `POST /visitor/devices` (public key registreren)
- `GET /visitor/wallets` · `GET /visitor/wallets/{wallet}` · `GET /visitor/wallets/{wallet}/transactions`
- `POST /visitor/wallets/{wallet}/topups` 🔁 – maakt `payment_intent`, retourneert PSP-checkout
- `POST /visitor/wallets/{wallet}/media` 🔁 – polsband koppelen (code op polsband)
- `POST /visitor/wallets/{wallet}/offline-vouchers` 🔁 – offline bestedingsruimte ophalen
- `POST /visitor/wallets/{wallet}/refund-requests` 🔁
- `POST /visitor/wallets/{wallet}/block` – verlies melden

**Organizer**
- `events`, `sites`, `zones`, `points-of-sale` (CRUD)
- `products`, `categories`, `price-lists`, `menus`, `deposit-types`, `vat-rates`
- `devices`, `device-enrollments` (enrollmentcode/QR genereren), `local-servers`
- `pos-operators`, `shifts` (lezen, afsluiten)
- `wallets` (zoeken, details, blokkeren), `wallets/{w}/adjustments` 🔁 (correctie, vier-ogen)
- `refunds` (goedkeuren 🔁), `settlements`, `payouts`, `reconciliations`
- `reports/*`, `exports` 🔁
- `members`, `roles`, `api-keys`, `webhook-endpoints`, `branding`, `domains`
- `audit-logs` (lezen)

**Admin**
- `tenants` (onboarding, suspend), `plans`, `subscriptions`, `fee-rules`, `platform-invoices`
- `impersonations` (start met reden + duur), `feature-flags`
- `ledger/verify` (hash-chain-controle), `incidents`, `risk/alerts`

**Device**
- `POST /device/enroll` – enrollmentcode + public key + attestation → device token
- `GET /device/config?since={version}` – ondertekende config-snapshot (catalogus, prijzen, operators, offline-limieten)
- `GET /device/blocklist?since={version}` – delta
- `POST /device/authorize` 🔁 – online saldo-autorisatie van een betaling (optioneel, real-time pad)
- `POST /device/heartbeat`

**Sync**
- Vervangen door de Edge API (Sprint 6), zie hieronder en [OFFLINE-PROTOCOL.md](OFFLINE-PROTOCOL.md).

**Edge (EventOS Local Server, Sprint 6)** — `Authorization: Bearer eosls_…` (behalve enroll)
- `POST /edge/enroll` – eenmalige code + CSR → servercertificaat, site-CA, platformsleutel, token (throttled)
- `GET /edge/config` – Ed25519-getekende configuratie (beleid, catalogus per terminal, categorieën, toestellen, per terminal de medewerkers met hun kassa-PIN-hash)
- `POST /edge/devices/enroll` – POS-registratie via de Local Server (code + CSR → clientcertificaat)
- `POST /edge/allocations` 🔁 – offline budgetten reserveren (D 2100.W / C 2110.W), getekende toekenningen
- `GET /edge/allocations` – status (terugroepen, gesloten) · `POST /edge/allocations/{id}/release` – afrekenen
- `POST /edge/sync/batches` 🔁 – ondertekende autorisaties (idempotent per batch en per `tx`)
- `POST /edge/heartbeat` · `GET /edge/reconciliation`

**Organizer – offline beheer** (`/organizations/{org}/events/{event}/edge/…`, recht `managePos`)
- `servers` (GET/POST, `/{id}/revoke`), `devices` (GET/POST, `/{id}/revoke`), `policy` (GET/PUT), `status`
- `transactions` (GET, `?status=conflict`), `transactions/{tx}/resolve` (`accept`/`write_off` + notitie; ook `viewFinance`)
- `allocations/{id}/recall`
- **Sprint 8 – synchronisatie** ([OFFLINE-PROTOCOL.md §8.1–8.3](OFFLINE-PROTOCOL.md)):
  - `sync-status`: per Local Server de kop in cloud en lokaal, ontbrekende `server_seq`-reeksen, batches, open quarantaine, reviews, conflicten en allocaties.
  - `anomalies` (GET, `?status=open|resolved&kind=quarantine|review&server=`) en `anomalies/{id}` (met het letterlijke record).
  - `anomalies/{id}/resolve`: `{action: dismiss|reprocess|acknowledge, note}`, notitie verplicht, ook `viewFinance`, geauditeerd. Foutcodes `anomaly_already_resolved` (409), `invalid_resolution` en `record_unavailable` (422).
  - Een sync-resultaat `rejected` bevat nu `quarantine: <uuid>`. Een laat record dat een gat vult, krijgt `late: true`. Nieuwe weigercodes: `allocation_unknown` en `server_seq_reused`. `server_seq_replayed` verdwijnt.
  - `release` met records in quarantaine: `409 unsynced_transactions` met `quarantined_count` en `quarantined_amount`.

**Integrations**
- `GET /integrations/events/{e}/sales` · `GET /integrations/wallets/{w}`
- `POST /integrations/wallets/{w}/credits` 🔁 – bv. vrijwilligersmuntjes, ticketing-tegoed
- `POST /integrations/ticketing/attendees` 🔁 – import

🔁 = financieel of niet-idempotent van nature → **`Idempotency-Key` verplicht**.

### 2.2 Gebouwd in Sprint 4 (cashless wallet en payment engine)

Alle bedragen zijn **integer eurocenten**. 🔁 = header `Idempotency-Key` (16–64 tekens `[A-Za-z0-9_-]`) verplicht; zelfde sleutel → zelfde resultaat (`200` in plaats van `201`), zelfde sleutel met andere inhoud → `422 idempotency_key_reused`.

**Visitor** (`{wallet}` resolvet enkel wallets van de ingelogde bezoeker)

| Methode en pad | Wat |
|---|---|
| `POST /visitor/wallets/{wallet}/topups` 🔁 | Start online opwaardering: maakt topup + `payment_intent`, geeft `payment.checkout_url` terug. Saldo verandert pas na bevestiging door de provider. |
| `GET /visitor/wallets/{wallet}/topups/{topup}` | Status; vraagt de provider zolang de betaling open is (`pending` → `succeeded`/`failed`/`cancelled`/`expired`). |
| `GET /visitor/wallets/{wallet}/transactions` | Uit het subgrootboek: `available_change`, `reserved_change`, `available_after`, `reverses`. |
| `GET`/`POST /visitor/wallets/{wallet}/refunds` 🔁 | Online betaald tegoed terugvragen (zonder `amount` = alles). |
| `GET`/`POST /visitor/wallets/{wallet}/reservations` 🔁 · `POST …/reservations/{id}/release` | Offline budget reserveren en vrijgeven. |

**Organizer** (onder `/organizations/{organization}/events/{event}`; rechten tussen haakjes)

| Methode en pad | Wat |
|---|---|
| `GET wallets` · `GET wallets/{wallet}` · `GET wallets/{wallet}/transactions` | Wallets van het event (`event.wallets.view`) |
| `POST wallets/lookup` | Wallet opzoeken met de roterende QR-code (kassa) |
| `POST wallets/{wallet}/block` · `…/unblock` | Blokkeren met reden / deblokkeren (`event.wallets.manage`) |
| `POST wallets/{wallet}/topups` 🔁 | Kassa-opwaardering `pos_cash` of `pos_card` (`event.wallets.topup`) |
| `POST wallets/{wallet}/refunds` 🔁 | Tegoed terugbetalen via de provider (`event.refunds.create`) |
| `POST pos/terminals/{terminal}/sales` 🔁 | Verkoop met `wallet` (uuid) of `qr`, producten uit de catalogus – zie **§2.3** (Sprint 5 vervangt de vrije `purchases` uit Sprint 4) |
| `GET refunds` | Alle refunds van het event |
| `GET finance/report` | Financieel rapport uit het grootboek (`event.finance.view`) |
| `GET finance/revenue` | Sprint 8: omzet per verkooppunt en per terminal, online/offline, opwaarderingen, refunds, openstaande offline allocaties, reconciliatieverschillen (`event.finance.view`) |

Op organisatieniveau (`finance.view`):
- `GET`/`POST /organizations/{organization}/finance/reconciliations` en `GET …/{id}`.
- Sinds Sprint 8:
  - `GET …/finance/revenue`: omzet per evenement.
  - `GET …/finance/discrepancies?status=&check=`: het register van reconciliatieverschillen.
  - `POST …/finance/discrepancies/{id}/resolve`: `{resolution: explained|corrected, note (≥ 10), correction_reference (verplicht bij corrected)}`. Er wordt niets geboekt; de actie wordt geauditeerd ([ADR-0009](adr/0009-no-automatic-correction-of-financial-differences.md)).

**Webhooks**: `POST /api/v1/webhooks/payments/{provider}`. `200` = verwerkt, dubbel (`duplicate`) of genegeerd; `400` = ongeldige handtekening; `500` = verwerking mislukt (provider probeert opnieuw).

**Foutcodes (409 tenzij anders vermeld)**: `insufficient_funds`, `wallet_not_active`, `event_not_open`, `refund_exceeds_online_payments`, `already_reversed`, `nothing_to_refund`, `payment_provider_unavailable` (503), `reservation_limit` (422), `idempotency_key_reused` (422).

### 2.3 Productcatalogus en POS (Sprint 5)

Volledige specificatie: [`openapi/eventos-pos.yaml`](openapi/eventos-pos.yaml) (OpenAPI 3.1); model, regels en tests: [`POS.md`](POS.md). Onder `/organizations/{organization}/events/{event}`:

| Methode en pad | Wat (recht) |
|---|---|
| `GET`/`POST product-categories` · `PATCH`/`DELETE product-categories/{category}` | Categorieën (`event.catalog.view` / `event.catalog.manage`) |
| `GET`/`POST products` · `GET`/`PATCH products/{product}` · `POST …/activate` · `POST …/deactivate` | Producten met btw-tarief en statiegeld |
| `GET`/`POST products/{product}/prices` · `DELETE …/prices/points-of-sale/{pointOfSale}` | Prijshistoriek; nieuwe prijs (standaard of per verkooppunt) |
| `GET`/`POST points-of-sale` · `GET`/`PATCH points-of-sale/{pos}` | Bars, foodstands, kassa's (`event.pos.manage`) |
| `GET`/`PUT points-of-sale/{pos}/products` · `PUT`/`DELETE …/products/{product}` | Producten aan verkooppunten koppelen |
| `GET`/`POST points-of-sale/{pos}/terminals` · `PATCH terminals/{terminal}` | Meerdere terminals per verkooppunt |
| `GET`/`POST terminal-assignments` · `DELETE terminal-assignments/{id}` | Medewerkers toewijzen aan verkooppunt of terminal |
| `GET pos/terminals` · `GET pos/terminals/{t}/catalog` | Mijn terminals en hun productgrid (toegewezen medewerkers) |
| `POST pos/terminals/{t}/cart` | Winkelmandje berekenen |
| `POST pos/terminals/{t}/sales` 🔁 · `GET pos/terminals/{t}/sales` | Afrekenen met de wallet (bon + betalingsbevestiging), historiek van de terminal |
| `GET sales` · `GET sales/{sale}` | Verkoophistoriek (`event.sales.view`), bon |
| `POST sales/{sale}/void` 🔁 · `POST sales/{sale}/refunds` 🔁 | Annuleren (`event.sales.void`, eigen verkoop binnen 10 min) · refund per regel of volledig (`event.refunds.create`) |

**Foutcodes**: `price_changed` (409, met `expected_total`, `amount` en `lines`), `terminal_inactive`, `sale_not_voidable`, `void_window_expired`, `sale_already_refunded` (409); `product_unavailable`, `product_not_sold_here`, `price_missing`, `invalid_cart`, `unknown_line`, `refund_exceeds_line`, `user_cannot_sell` (422); niet toegewezen aan de terminal → 403.

**Kassa-PIN (Sprint 7)** — eigen account, `auth:sanctum`
- `PUT /me/pos-pin` `{current_password, pin, pin_confirmation}` → 204. Zes cijfers; zwakke PIN's (≤ 2 verschillende cijfers, oplopende of aflopende reeksen) → 422. Bcrypt; rate limit 10/min. `GET /me` toont alleen `pos_pin_set`.
- `DELETE /me/pos-pin` → 204. Met de volgende configuratieversie kan de medewerker zich niet meer aanmelden op een kassa.
- De POS-app gebruikt de cloud alleen bij de eenmalige toestelregistratie (`POST auth/login` met `device_name`, `GET me/organizations`, `GET organizations/{org}/events`, `GET …/pos/terminals`, `POST …/edge/devices`, `POST auth/logout`). Verkopen lopen altijd via de Local Server ([OFFLINE-PROTOCOL.md §6.6](OFFLINE-PROTOCOL.md)).

### 2.4 Event experience (Sprint 9)

Model, offline-bundel, push en toegankelijkheid: [`EVENT-EXPERIENCE.md`](EVENT-EXPERIENCE.md). Vertaalbare velden zijn objecten per taal (`{"nl": "…", "en": "…"}`); de standaardtaal is verplicht en alleen ingeschakelde talen zijn toegelaten.

**Beheer** onder `/organizations/{organization}/events/{event}` (bekijken: `event.view`, wijzigen: `event.content.manage`):

| Methode en pad | Wat |
|---|---|
| `GET`/`PATCH experience` · `POST`/`DELETE experience/logo` | Talen, standaardtaal, kleuren, contact en noodnummer, logo |
| `GET program` | Podia, artiesten en optredens |
| `POST stages` · `PATCH`/`DELETE stages/{stage}` | Podia |
| `POST artists` · `PATCH`/`DELETE artists/{artist}` · `POST`/`DELETE artists/{artist}/image` | Artiesten en foto |
| `POST performances` · `PATCH`/`DELETE performances/{performance}` | Optredens. Overlap op hetzelfde podium → 422. Wijziging van tijd, podium of annulering stuurt een push naar wie het optreden als favoriet heeft (`push_error` bij een geweigerde push; de wijziging blijft bewaard) |
| `GET info` · `POST info/reorder` | Infopagina's en FAQ, volgorde |
| `POST info-pages` · `PATCH`/`DELETE info-pages/{infoPage}` | Praktische informatie |
| `POST faq` · `PATCH`/`DELETE faq/{faq}` | FAQ |
| `GET`/`POST news` · `PATCH`/`DELETE news/{news}` | Nieuws (`publish`: `now`, `draft` of een ISO-tijdstip voor gepland publiceren; `push: true` stuurt één melding) |
| `GET`/`POST push` | Verzonden meldingen · losse melding (`title` ≤ 65, `body` ≤ 240 tekens per taal) |

**Publiek** onder `/public` (geen login):

| Methode en pad | Wat |
|---|---|
| `GET events/{event}/content` | Inhoudsbundel met `ETag`; `If-None-Match` → `304`. Concept of onbekend → `404`. Rate limit `event-content` (120/min) |
| `POST push-devices` | Anoniem toestel registreren (`platform`, `token`, `locale`, `app_version`) → `{id, secret}` (secret maar één keer zichtbaar) |
| `PATCH`/`DELETE push-devices/{id}` | Token of taal bijwerken · toestel verwijderen (header `X-Device-Secret`) |
| `PUT`/`DELETE push-devices/{id}/subscriptions/{event}` | Volgen met `news`, `program_changes`, `favorites[]` · stoppen met volgen |

**Foutcodes**: `push_limit_reached` (429, meer dan `EVENTOS_PUSH_MAX_PER_HOUR` meldingen per evenement per uur); fout `X-Device-Secret` of onbekend toestel → 404.

### 2.5 SaaS en white-label (Sprint 10)

Details: [`SAAS.md`](SAAS.md), [`WHITE-LABEL.md`](WHITE-LABEL.md), [`BRANDED-APPS.md`](BRANDED-APPS.md).

**Organisator** onder `/organizations/{organization}`:

| Methode en pad | Wat |
|---|---|
| `GET subscription` · `GET entitlements` · `GET usage` · `GET plans` | Eigen abonnement, modules en limieten (met bron), gebruik, beschikbare pakketten |
| `PATCH branding` · `POST`/`DELETE branding/{logo,app-icon,welcome-image}` | Branding, lettertypes, welkomstscherm, e-mailbranding, afbeeldingen |
| `POST`/`DELETE events/{event}/experience/welcome-image` | Welkomstafbeelding van een evenement |
| `GET`/`POST domains` · `POST domains/{domain}/verify` · `DELETE domains/{domain}` | Eigen domeinen (DNS-TXT-verificatie) |
| `GET`/`POST apps` · `GET`/`PATCH`/`DELETE apps/{brandedApp}` · `POST apps/{brandedApp}/icon` · `POST apps/{brandedApp}/submit` | Eigen app aanmaken, instellen (alleen in `draft`) en aanvragen |

**Publiek**: `GET /public/app-config` (branding van het klantdomein), `GET /public/apps/{key}/config` (runtime-configuratie van een eigen app), `GET /public/tls-allowed` (on-demand TLS), `GET /public/events?organization={id}` (catalogus van één organisatie).

**Platform Admin** onder `/admin`:

| Methode en pad | Wat |
|---|---|
| `GET customers` · `GET customers/{organization}` | Klantenoverzicht en klantdetail |
| `PUT organizations/{organization}/modules/{module}` · `PUT …/limits/{limit}` · `GET …/usage` | Uitzonderingen per klant (reden verplicht), gebruik |
| `GET subscriptions` · `POST organizations/{organization}/subscriptions` · `POST …/subscription/status` | Abonnementen |
| `GET`/`POST plans` · `PATCH plans/{plan}` | Pakketten met modules, limieten en transactiefee |
| `GET finance` | Financiële totalen (MRR, ARR, volume, facturatie per maand) |
| `GET invoices` · `POST invoices/prepare` · `GET invoices/export` · `GET invoices/{draft}` · `POST invoices/{draft}/approve` · `POST invoices/{draft}/void` · `POST`/`DELETE invoices/{draft}/adjustments…` | Facturatievoorbereiding (nooit automatisch verstuurd) |
| `GET domains` · `POST domains/{id}/disable` · `POST domains/{id}/enable` | Domeinen van alle klanten |
| `GET apps` · `GET`/`PATCH apps/{id}` · `POST apps/{id}/status` · `GET apps/{id}/manifest` · `POST apps/{id}/releases` · `PATCH apps/{id}/releases/{release}` | Eigen apps, levenscyclus, build-manifest, releaseregister |

**Foutcodes**: `module_not_in_plan` (403), `plan_limit_reached` (403, met `limit`, `used`, `max`), `invalid_status_transition` (409), `build_number_not_increasing` (409), `app_not_editable` (409), `app_icon_missing` (422).

### 2.6 Operations en privacy (Sprint 11)

| Methode en pad | Grens | Doel |
|---|---|---|
| `GET /health` | public | Liveness: `{"status":"ok"}` (200) of `fail` (503). Met de header `X-Health-Token` het volledige rapport: database, cache, opslag, queue, financiële verschillen en heartbeats. Geeft 503 zodra een controle faalt. Bevat nooit persoonsgegevens ([OPERATIONS.md](OPERATIONS.md) §3) |
| `GET /visitor/me/export` | visitor | Alle gegevens van de bezoeker als JSON-download (`eventos-visitor-export/1`): profiel, toestellen, toestemmingen, wallets met transacties en refunds. Maximaal 5 keer per uur, en komt in het toegangsregister |
| `DELETE /visitor/me` | visitor | Account verwijderen (`{"password": "…"}`) → 204. Persoonsgegevens worden gewist, financiële records geanonimiseerd bewaard. Een fout wachtwoord geeft 422 `invalid_password`. Zolang er geld tegoed is: 409 `wallet_balance_remaining` |
| `GET /admin/privacy/access-log` | admin | Toegangsregister voor persoonsgegevens. Filters: `subject_type` (`visitor`, `user`) + `subject`, `organization`, `limit` (max. 500) |

Organizer-endpoints die persoonsgegevens van bezoekers tonen (`…/wallets`, `…/wallets/{id}`, `…/wallets/{id}/transactions`), schrijven automatisch een regel in het toegangsregister ([GDPR.md](GDPR.md) §6).

## 3. Versiebeheer

- Major-versie in de URL: `/api/v1`. Een nieuwe major (`/v2`) alleen bij breaking changes; `v1` blijft minimaal **12 maanden** ondersteund na release van `v2`.
- Binnen een major uitsluitend **additieve** wijzigingen (nieuwe velden, nieuwe endpoints, nieuwe enum-waarden — clients moeten onbekende enum-waarden tolereren).
- Uitfasering: headers `Deprecation` en `Sunset` (RFC 8594 / RFC 9745) + changelog in `packages/api-contracts/CHANGELOG.md`.
- **Native apps**: client stuurt `X-Client: pos-app/1.4.2 (android; build 142)`. De backend kan een minimale versie afdwingen (`426 Upgrade Required` met problem-details) – nooit midden in een event voor POS: minimale POS-versie wordt per event vastgezet bij go-live.
- **Offline protocol** heeft een eigen versie (`protocol_version` in de envelope), onafhankelijk van de API-versie; de server ondersteunt minimaal de huidige en vorige protocolversie.
- OpenAPI-diff (`oasdiff`) in CI faalt bij breaking changes binnen een major.

## 4. Idempotency

Doel: een request dat herhaald wordt (netwerkfout, retry, dubbele tik) heeft exact één effect.

1. Client stuurt `Idempotency-Key: <UUIDv7>` op elke 🔁-request. Ontbreekt die → `400` (`code: idempotency_key_required`).
2. Server slaat op: `(principal, key)` → `request_hash` (SHA-256 van methode + pad + canonical body), status, response.
3. Gedrag:
   | Situatie | Antwoord |
   |---|---|
   | Nieuwe key | Verwerken, response opslaan |
   | Zelfde key, zelfde hash, verwerking klaar | Opgeslagen response herhalen + header `Idempotent-Replayed: true` |
   | Zelfde key, verwerking bezig | `409 Conflict` (`code: idempotency_in_progress`), client probeert later opnieuw |
   | Zelfde key, andere hash | `422` (`code: idempotency_key_reused`) |
4. Opslag in MariaDB (`idempotency_keys`) **in dezelfde transactie** als de financiële mutatie; Redis alleen als snelle voorcontrole.
5. Bewaartermijn: 72 uur voor gewone requests. Voor offline transacties is de `tx_uuid` permanent uniek (`UNIQUE` op `offline_transactions.tx_uuid` en `orders.uuid`) – deduplicatie is daar dus onbeperkt in de tijd.
> **Sprint 4-implementatie:** de sleutel wordt per domeinobject bewaard (unieke index op `topups`, `sales` – met `request_hash` sinds Sprint 5 –, `refunds`, `wallet_reservations`) en gecontroleerd onder de rijlock van de wallet, in dezelfde transactie als de boeking. Een gelijktijdige herhaling wacht op de lock en krijgt daarna het bestaande resultaat (geen `409 idempotency_in_progress`). Een generieke `idempotency_keys`-tabel met opgeslagen responses volgt wanneer meer endpoints dit nodig hebben.

6. Daarnaast hebben financiële domeinobjecten een **natuurlijke unieke sleutel** (bv. `payment_intents.external_id`, `journal_entries(source_type, source_uuid)`) als tweede verdedigingslinie.

## 5. Authenticatie en autorisatie

| Principal | Mechanisme | Levensduur |
|---|---|---|
| Organizer-gebruiker | Sprint 2: SPA-sessie (HttpOnly-cookie, `SameSite=Lax`) + CSRF in het portaal; Sanctum bearer token (12 u) voor andere clients. Wachtwoordherstel, wachtwoordwijziging en deactivatie trekken alle tokens én sessies in. Gepland: verplichte MFA voor rollen met financiële rechten | Sessie 2 u idle, token 12 u |
| Platform-staf | Aparte guard + aparte cookie-naam/domein, WebAuthn verplicht, IP-allowlist/VPN | Sessie 8 u, idle 30 min |
| Bezoeker | Access token (15 min) + refresh token (roterend, 60 dagen), gebonden aan `visitor_device` | — |
| Toestel (POS) | Device access token (24 u) verkregen met device-sleutel; elke request ondertekend (`Signature-Input`/`Signature`, RFC 9421, ES256) | Sleutel tot revocatie |
| Local Server | mTLS-clientcertificaat (uitgegeven per event, kort geldig: einddatum event + 7 dagen) | Per event |
| Tenant-systeem | API-key `eos_live_…` / `eos_test_…`, gehasht opgeslagen, scopes | Tot revocatie / verloop |

Autorisatie: **policy per resource** (Laravel Policies), permissies via rollen per lidmaatschap, optioneel beperkt tot event. Elke query in de organizer-grens loopt via `TenantContext` (zie [MULTI-TENANCY.md](MULTI-TENANCY.md)).

## 6. Overige afspraken

| Thema | Afspraak |
|---|---|
| Paginering | Cursor-based: `?cursor=…&limit=50` (max 200); response `meta.next_cursor`. |
| Filtering/sortering | `?filter[status]=active&sort=-created_at`, whitelist per endpoint. |
| Rate limiting | Per principal + IP, via Redis; headers `RateLimit-*` (IETF draft). Aparte, ruimere buckets voor `device`/`sync`. |
| Request-ID | `X-Request-Id` in/uit; gelogd en meegegeven aan queues. |
| Concurrency op beheerobjecten | `ETag` + `If-Match` voor updates (optimistic locking via `version`). |
| Tijd | Server retourneert `Date`; toestellen berekenen klokoffset. |
| Uitgaande webhooks | JSON, `EventOS-Signature: t=…,v1=HMAC-SHA256`, retries met exponentiële backoff (tot 24 u), at-least-once → ontvangers dedupliceren op `event.id`. |
| CORS | Alleen eigen frontends en geverifieerde white-label domeinen. |

## 7. Voorbeeld

```http
POST /api/v1/visitor/wallets/0193a5c2-7b1e-7cc1-9f3e-2a1b4c5d6e7f/topups
Authorization: Bearer …
Idempotency-Key: 0193a5c3-01aa-7d2e-8f00-1234567890ab
Content-Type: application/json

{ "amount": { "amount": 2000, "currency": "EUR" }, "method": "bancontact", "return_url": "eventos://topup/return" }
```

```http
HTTP/1.1 201 Created
Content-Type: application/json

{
  "id": "0193a5c3-0f10-7aa0-b3c1-8e9f00112233",
  "status": "pending",
  "amount": { "amount": 2000, "currency": "EUR" },
  "checkout_url": "https://psp.example/checkout/…"
}
```

```http
HTTP/1.1 422 Unprocessable Content
Content-Type: application/problem+json

{
  "type": "https://docs.eventos.example/errors/max-balance-exceeded",
  "title": "Maximum saldo overschreden",
  "status": 422,
  "code": "max_balance_exceeded",
  "detail": "Het maximale saldo voor dit event is € 150,00.",
  "request_id": "req_…"
}
```
