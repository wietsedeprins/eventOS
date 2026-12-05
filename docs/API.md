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
| Inbound webhooks | `/webhooks/{provider}` | PSP's, ticketing | Provider-signatuur + IP-checks waar mogelijk | `hooks.<domein>` |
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
- `POST /sync/batches` 🔁 – batch van ondertekende envelopes, zie [OFFLINE-PROTOCOL.md](OFFLINE-PROTOCOL.md)
- `GET /sync/batches/{batch}` – resultaat per transactie
- `GET /sync/balances?event={e}&since={cursor}` – saldo-deltas voor Local Server-schaduwsaldo
- `GET /sync/cursor` – laatste bevestigde `device_seq`/hash per toestel

**Integrations**
- `GET /integrations/events/{e}/sales` · `GET /integrations/wallets/{w}`
- `POST /integrations/wallets/{w}/credits` 🔁 – bv. vrijwilligersmuntjes, ticketing-tegoed
- `POST /integrations/ticketing/attendees` 🔁 – import

🔁 = financieel of niet-idempotent van nature → **`Idempotency-Key` verplicht**.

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
