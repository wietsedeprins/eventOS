# EventOS Backend API

Laravel 13 · PHP 8.4 · MariaDB · Redis · Sanctum. Modulaire monolith volgens [docs/ARCHITECTURE.md](../../docs/ARCHITECTURE.md).

> **Status: Sprint 2 – platformbeheer en organizer portal.** Bovenop de multi-tenant basis van Sprint 1 (authenticatie, organisaties, leden, uitnodigingen, rollen en rechten, events, abonnementen, auditlog): SPA-sessies voor de Vue-apps, branding met logo-upload, eventlocaties, een organisatiedashboard, platformstatistieken en -instellingen, en demo-data.

## Snel starten (lokaal)

Vereisten: PHP 8.4, Composer, MariaDB 10.11+ (11.4 aanbevolen), optioneel Redis.

```bash
cp .env.example .env
```

```bash
composer install
```

```bash
php artisan key:generate
```

```bash
php artisan migrate --seed
```

```bash
php artisan storage:link
```

```bash
php artisan serve
```

Of via Docker (vanuit de repository-root):

```bash
docker compose -f infra/compose/docker-compose.dev.yml up -d --build
```

```bash
docker compose -f infra/compose/docker-compose.dev.yml exec backend php artisan migrate --seed
```

De API is dan bereikbaar op `http://localhost:8080/api/v1`, Mailpit op `http://localhost:8025`.

### Demo-data

```bash
php artisan eventos:demo
```

Idempotent en geweigerd in productie. Alle accounts hebben het wachtwoord `EventOS-demo-2027`:

| Account | Rol |
|---|---|
| `admin@eventos.test` | Platform Superadmin |
| `beheerder@zomerklanken.test` | Organisatiebeheerder van **Zomerklanken vzw** (actief, Pro-plan, eigen logo en kleuren) |
| `eventmanager@zomerklanken.test` | Eventmanager bij Zomerklanken |
| `medewerker@zomerklanken.test` | Medewerker bij Zomerklanken, in het team van het festival |
| `beheerder@stadsfeesten-noord.test` | Organisatiebeheerder van **Stadsfeesten Noord** (een tweede tenant, om isolatie te tonen) |
| `bezoeker@eventos.test` | **Bezoeker** (bezoekersapp) met een wallet op Zomerklanken Festival 2027: € 32 beschikbaar, € 10 gereserveerd voor offline betalen, vier transacties |

Zomerklanken heeft *Zomerklanken Festival 2027* (gepubliceerd, Citadelpark Gent, met team), *Winterklanken 2027* (concept) en *Festival 2026* (gearchiveerd), plus een openstaande uitnodiging. *Jeugdhuis De Kelder* wacht op activatie door het platform.

Een Platform Superadmin kan **alleen** via de console worden aangemaakt (nooit via de API):

```bash
php artisan eventos:platform-admin ops@example.com
```

## Tests

De tests draaien tegen een **echte MariaDB** (`eventos_testing`, zie `phpunit.xml`), omdat ze samengestelde foreign keys, gegenereerde kolommen en triggers controleren die SQLite niet ondersteunt.

```bash
php artisan test
```

De concurrency-tests hebben een tweede database nodig die de testgebruiker mag migreren (zonder die database worden ze overgeslagen; in CI zijn ze verplicht via `CONCURRENCY_TESTS_REQUIRED=1`):

```bash
sudo mysql -e "CREATE DATABASE eventos_concurrency; GRANT ALL ON eventos_concurrency.* TO 'eventos'@'localhost';"
```

| Suite | Inhoud |
|---|---|
| `tests/Feature/Auth` | Registratie, login/logout, token-expiratie, rate limiting, wachtwoordherstel, wachtwoord wijzigen |
| `tests/Feature/Organizations` | Organisaties, meerdere organisaties per gebruiker, leden, laatste-beheerder-regel, uitnodigingen, organisatiestatussen |
| `tests/Feature/Events` | Events, zichtbaarheid per rol, statusmachine, event-teams |
| `tests/Feature/Admin` | Platform Admin-grens, plannen, abonnementen, gebruikers deactiveren, console-command |
| `tests/Feature/Security` | **Tenantgrenzen**: elke tenant-route wordt automatisch aangevallen vanuit een andere organisatie; DB-constraints, append-only audit, foutformaat |
| `tests/Feature/Auth/SpaSessionTest` | SPA-sessies: login zonder token, CSRF, sessie-intrekking, cookies van een ander origin |
| `tests/Feature/Organizations/BrandingTest` · `DashboardTest` | Branding en logo-upload (validatie, hercodering, opslag per tenant), dashboard per rol |
| `tests/Feature/Events/EventLocationTest` | Locatievelden, filters, archiveren, `abilities` |
| `tests/Feature/Admin/AdminPortalTest` · `DemoDataTest` | Statistieken, instellingen (en hun effect op registratie), cross-tenant lijsten, demo-command |
| `tests/Feature/Payments` | **Financieel**: online opwaarderen via de sandbox-provider, dubbele webhook, dubbele betaalopdracht, ongeldige handtekening, mislukte opwaardering, onvoldoende saldo, aankopen met btw/statiegeld, refunds (aankoop en uitbetaling, ook mislukt), walletblokkering, reserveringen, kaartdata, tenantgrenzen, reconciliatie |
| `tests/Concurrency` | **Echte gelijktijdigheid**: parallelle PHP-processen (`tests/Concurrency/worker.php`) tegen de database `eventos_concurrency` — gelijktijdige betalingen, dezelfde webhook en hetzelfde betaalverzoek tegelijk |
| `tests/Unit` | Statusovergangen, consistentie van rollen en rechten |

## Structuur

```
src/
├── Shared/                    # Kernel: TenantContext, TenantScope, BelongsToOrganization, HasPublicUuid,
│                              # ProblemDetails (RFC 9457), RequestId, SecurityHeaders, service provider
└── Modules/
    ├── Identity/              # users, roles, permissions, role_permissions · auth, profiel, Platform Admin-gebruikers
    ├── Tenancy/               # organizations, organization_user, invitations · tenant-middleware, leden
    ├── Events/                # events, event_users · event-autorisatie
    ├── Billing/               # plans, subscriptions
    └── Audit/                 # audit_logs (append-only) · AuditLogger
```

(Sprint 2 voegt de module `Platform/` toe: `platform_settings`, statistieken, `eventos:demo`.)

Elke module heeft `Models`, `Http` (Controllers, Requests, Resources), `Database/Migrations` en waar nodig `Actions`, `Policies`, `Enums`.

## Tenant-isolatie (hoe het werkt)

1. Route `organizations/{organization}/…` → middleware `tenant` (`ResolveOrganization`) zoekt de organisatie op **UUID**, controleert het lidmaatschap van de ingelogde gebruiker en bindt de `TenantContext`. Geen lid → **404** (het bestaan van de organisatie wordt niet prijsgegeven).
2. Die middleware draait vóór route model binding (middleware-prioriteit in `bootstrap/app.php`), zodat `{event}`, `{member}`, … al binnen de tenant-scope worden opgezocht.
3. Tenant-modellen (`Membership`, `Invitation`, `Event`, `EventUser`, `Subscription`) gebruiken `BelongsToOrganization`: elke query krijgt `WHERE organization_id = ?`; zonder context wordt een **exception** gegooid; `organization_id` wordt automatisch gezet en is onwijzigbaar. Cross-tenant code moet expliciet `Model::acrossTenants()` gebruiken.
4. Samengestelde foreign keys (`event_users (organization_id, event_id) → events`, `(organization_id, user_id) → organization_user`) laten de database zelf kruisverwijzingen weigeren.
5. Policies controleren rechten altijd via het lidmaatschap in de `TenantContext`.
6. De context wordt na elk request gewist (veilig voor long-running workers).

Status van de organisatie: `pending` en `active` volledig bruikbaar; `suspended` alleen lezen; `closed` alleen het organisatierecord zelf.

## Authenticatie voor de SPA's

Het Organizer Portal en de Platform Admin draaien op **hetzelfde origin** als de API (lokaal via de Vite-proxy, in productie via de reverse proxy). Daardoor werkt Sanctum in *stateful* modus:

1. De SPA haalt `GET /sanctum/csrf-cookie` op en stuurt daarna bij elke schrijfactie de header `X-XSRF-TOKEN`.
2. `POST /api/v1/auth/login` start een **sessie** (HttpOnly-cookie, database-driver) en geeft `auth.token_type = "session"` zonder token. Zonder sessie (mobiele apps, scripts) blijft het een bearer token.
3. `POST /auth/logout` beëindigt de sessie; wachtwoordherstel, wachtwoordwijziging, deactivatie en `logout-all` trekken **alle** tokens en sessies van de gebruiker in.

Toegelaten origins: `SANCTUM_STATEFUL_DOMAINS`. Er wordt nooit een token in `localStorage` bewaard.

## Rollen en rechten

Rollen en rechten staan in code (`Identity/Authorization`) en worden met `php artisan eventos:sync-roles` (ook in de seeder) naar de database gesynchroniseerd.

| Recht | Organisatiebeheerder | Eventmanager | Medewerker |
|---|:-:|:-:|:-:|
| `organization.view` | ✅ | ✅ | ✅ |
| `organization.update` | ✅ | | |
| `members.view` | ✅ | ✅ | |
| `members.invite` / `members.update` / `members.remove` | ✅ | | |
| `roles.view` | ✅ | ✅ | |
| `events.view_all` / `events.create` / `events.manage_all` | ✅ | ✅ | |
| `subscription.view` / `audit.view` | ✅ | | |

Eventrollen (per event toegewezen via `event_users`):

| Recht | Eventmanager (event) | Medewerker (event) |
|---|:-:|:-:|
| `event.view` | ✅ | ✅ |
| `event.update` / `event.change_status` | ✅ | |
| `event.members.view` / `event.members.manage` | ✅ | |
| `event.delete` | alleen via `events.manage_all` | |
| `event.wallets.view` / `event.wallets.manage` | ✅ | |
| `event.wallets.topup` (kassa-opwaardering) / `event.sales.create` (verkopen) | ✅ | ✅ |
| `event.refunds.create` / `event.finance.view` | ✅ | |

`finance.view` (reconciliatie) is een organisatierecht van de organisatiebeheerder. Wie `events.manage_all` heeft, heeft alle eventrechten.

**Platform Superadmin** is geen rol maar de vlag `users.is_platform_admin`. Die geeft uitsluitend toegang tot `/api/v1/admin/*` en **geen** impliciete toegang tot organisaties.

## Endpoints (v1)

Alle fouten zijn `application/problem+json` met een stabiele `code`. Lijsten zijn cursor-gepagineerd (`?cursor=…&limit=50`, max 200). Publieke ID's zijn altijd UUIDv7.

| Methode | Pad | Wie |
|---|---|---|
| POST | `/auth/register` · `/auth/login` · `/auth/forgot-password` · `/auth/reset-password` | publiek (rate-limited) |
| POST | `/auth/logout` · `/auth/logout-all` | ingelogd |
| GET/PATCH | `/me` · PUT `/me/password` · GET `/me/organizations` | ingelogd |
| POST | `/organizations` | ingelogd (wordt beheerder) |
| POST | `/invitations/preview` · `/invitations/register` | publiek (token in body) |
| POST | `/invitations/accept` | ingelogd, e-mail moet overeenkomen |
| GET/PATCH | `/organizations/{org}` | lid / `organization.update` |
| GET | `/organizations/{org}/roles` | `roles.view` |
| GET · PATCH · DELETE | `/organizations/{org}/members[/{member}]` | `members.*` (iedereen mag zelf vertrekken) |
| GET · POST · DELETE | `/organizations/{org}/invitations[/{invitation}]` | `members.invite` |
| GET | `/organizations/{org}/subscription` · `/audit-logs` | `subscription.view` · `audit.view` |
| GET · POST | `/organizations/{org}/events` | zichtbare events · `events.create` |
| GET · PATCH · DELETE | `/organizations/{org}/events/{event}` | `event.view` · `event.update` · `event.delete` (enkel draft) |
| POST | `/organizations/{org}/events/{event}/status` | `event.change_status` |
| GET · POST · PATCH · DELETE | `/organizations/{org}/events/{event}/members[/{eventMember}]` | `event.members.*` |
| GET | `/platform` | publiek: platformnaam, registratie open?, mededeling |
| GET | `/organizations/{org}/dashboard` | lid (inhoud volgens rechten) |
| GET · PATCH | `/organizations/{org}/branding` | lid · `organization.update` |
| POST · DELETE | `/organizations/{org}/branding/logo` | `organization.update` (PNG/JPEG/WebP, max. 2 MB) |
| * | `/admin/organizations[/{org}[/status\|/subscriptions]]` · `/admin/plans` · `/admin/users[/{user}[/status]]` · `/admin/audit-logs` | Platform Superadmin |
| GET | `/admin/stats` · `/admin/events` · `/admin/subscriptions` | Platform Superadmin (cross-tenant, alleen lezen) |
| GET · PATCH | `/admin/settings` | Platform Superadmin |

### Bezoekersapp (v1)

| Methode | Pad | Wie |
|---|---|---|
| GET | `/public/events` (`?q=`, `per_page`) · `/public/events/{event}` | publiek: enkel gepubliceerde/live events van actieve organisaties, met branding en bezoekersinformatie |
| GET | `/public/keys` | publiek: Ed25519-sleutel(s) om walletsnapshots te verifiëren |
| POST | `/visitor/auth/register` · `login` · `refresh` · `forgot-password` · `reset-password` | publiek (rate-limited); `device` {name, platform, app_version} |
| POST | `/visitor/auth/logout` | bezoeker: meldt dit toestel af |
| GET · PATCH | `/visitor/me` · PUT `/visitor/me/password` | bezoeker (wachtwoord wijzigen meldt andere toestellen af) |
| GET · DELETE | `/visitor/me/devices[/{device}]` | bezoeker: toestellen bekijken, verloren toestel afmelden |
| POST | `/visitor/events/{event}/wallet` | bezoeker: evenement kiezen → wallet openen (201) of teruggeven (200) + toestemming voor die organisator |
| GET | `/visitor/wallets[/{wallet}]` · `/visitor/wallets/{wallet}/transactions` (`?before=&limit=`) | bezoeker: eigen wallets, saldo + ondertekende snapshot, historiek uit het ledger |
| POST · GET | `/visitor/wallets/{wallet}/topups[/{topup}]` | bezoeker: online opwaardering starten (`amount` in cent, 500–25000, `Idempotency-Key`) → `payment.checkout_url`; status opvolgen |
| GET · POST | `/visitor/wallets/{wallet}/refunds` | bezoeker: online betaald tegoed terugvragen (`Idempotency-Key`) |
| GET · POST | `/visitor/wallets/{wallet}/reservations[/{id}/release]` | bezoeker: offline budget reserveren / vrijgeven (`Idempotency-Key`) |
| GET · POST | `/visitor/wallets/{wallet}/qr` | bezoeker: status · QR-code aanmaken/vernieuwen (geheim één keer in het antwoord) |
| POST | `/visitor/wallets/{wallet}/qr/block` | bezoeker: QR-code blokkeren (`reason`: lost, stolen, other) |

**Beveiliging.** `{wallet}` wordt alleen opgezocht onder de wallets van de aangemelde bezoeker (anders 404) en zet daarna de tenant-context op de organisatie van de wallet. Visitor-tokens worden op user-, organizer- en adminroutes geweigerd (401) en omgekeerd. Een organisator ziet alleen bezoekers die een van zijn events kozen (`visitor_tenant_consents`).

**Ledger.** `LedgerService::post()` en `reverse()` (tegenboeking) zijn het enige schrijfpad: dubbel boekhouden (debet = credit), idempotent op `(source_type, source_uuid)`, hash-keten per organisatie (`verifyChain()`), append-only via databasetriggers, en een walletsaldo kan nooit negatief worden. `wallet_accounts` (saldo per subrekening) en het append-only `wallet_ledger` worden in dezelfde transactie bijgewerkt.

### Cashless en betalingen (Sprint 4)

Organisatorendpoints onder `/organizations/{org}/events/{event}`: `wallets` (lijst, detail, transacties, `lookup` met QR, `block`/`unblock`, kassa-`topups`, `refunds`), `refunds`, `finance/report`. Op organisatieniveau `finance/reconciliations`. Providerwebhooks: `POST /api/v1/webhooks/payments/{provider}`. Details, boekingen en regels: [docs/FINANCIAL-ARCHITECTURE.md §8](../../docs/FINANCIAL-ARCHITECTURE.md) en [docs/API.md §2.2](../../docs/API.md).

### Productcatalogus en POS (Sprint 5)

Modules `Catalog` (categorieën, producten, prijshistoriek met uitzondering per verkooppunt) en `Pos` (verkooppunten, terminals, kassatoewijzingen, winkelmandje, verkoop met walletbetaling, historiek, annulering en refund per regel). Elke verkoop is gekoppeld aan evenement, organisatie, terminal en journaalpost. Prijzen worden altijd door de server berekend; `expected_total` beschermt tegen een prijswijziging net voor het afrekenen (`409 price_changed`).

- API-specificatie: [`docs/openapi/eventos-pos.yaml`](../../docs/openapi/eventos-pos.yaml) (OpenAPI 3.1) · uitleg en regels: [`docs/POS.md`](../../docs/POS.md)
- Annuleervenster voor kassiers: `EVENTOS_POS_VOID_WINDOW_MINUTES` (standaard 10)
- Demo: de festivaldemo heeft een Hoofdbar (3 terminals), VIP-bar en foodstand met catalogus; `medewerker@zomerklanken.test` is toegewezen aan de Hoofdbar.

**Sandbox-betalingen.** Een opwaardering in de app geeft een `checkout_url` naar `/sandbox/checkout/{ref}` op deze backend: kies *Betalen*, *mislukken* of *annuleren*; de uitkomst komt binnen als ondertekende webhook, zoals bij een echte provider. Er wordt geen echt geld verrekend en er worden geen kaartgegevens gevraagd.

**Onderhoud.** `php artisan eventos:finance:maintain` (via de scheduler elke 5 minuten; met `--reconcile` dagelijks) sluit verlopen betalingen af, probeert onbeantwoorde refunds opnieuw en geeft verlopen reserveringen vrij. Draai in productie `php artisan schedule:work` of een cron voor `schedule:run`.

**QR-code (EOS1).** `EOS1:{medium}:{stap}:{mac}` met stap = unix-tijd / 30 en mac = HMAC-SHA256 (16 bytes, base64url) met het geheim van het medium. Geldig ±1 stap. Testvectoren: [`docs/test-vectors`](../../docs/test-vectors), gedeeld met de app.

Eventlijsten verbergen gearchiveerde events tenzij `include_archived=1`; filters `status` en `search` (naam, locatie, stad). Een eventdetail bevat `abilities` (wat de huidige gebruiker mag), zodat de UI geen rechten hoeft na te bouwen.

## Platforminstellingen

Via `PATCH /admin/settings` (of de Platform Admin): `platform_name`, `support_email`, `allow_registration` (uit = alleen via uitnodiging, `POST /auth/register` geeft 403 `registration_disabled`), `allow_organization_creation` (uit = alleen platformbeheerders maken organisaties) en `announcement` (banner in het portaal). Elke wijziging wordt geaudit.

## Configuratie

| Variabele | Betekenis |
|---|---|
| `EVENTOS_PORTAL_URL` | Basis-URL voor links in e-mails (uitnodiging, wachtwoordherstel) |
| `EVENTOS_TOKEN_TTL_MINUTES` | Levensduur van API-tokens (standaard 720) |
| `EVENTOS_ADMIN_IP_ALLOWLIST` | Komma-gescheiden IP's/CIDR's voor de admin-grens (verplicht in productie) |
| `SANCTUM_STATEFUL_DOMAINS` | Hosts van de SPA's die een sessie krijgen (lokaal poorten 5173 en 5174) |
| `SESSION_DRIVER` / `SESSION_LIFETIME` | `database` / 120 minuten inactiviteit |
| `HASH_DRIVER` | `argon2id` (tests gebruiken bcrypt voor snelheid) |
| `EVENTOS_SNAPSHOT_SIGNING_KEY` | Ed25519-seed (base64, 32 bytes) voor walletsnapshots; maak aan met `php artisan eventos:signing-key`. **Verplicht in productie**; lokaal wordt een sleutel afgeleid van `APP_KEY` |
| `EVENTOS_VISITOR_APP_LINK` | Basis van deep links in bezoekersmails (standaard `eventos://app`) |
| `EVENTOS_VISITOR_ACCESS_TTL_MINUTES` · `EVENTOS_VISITOR_REFRESH_TTL_DAYS` | Levensduur access token (15 min) en refresh token (60 dagen) |
| `EVENTOS_PAYMENT_PROVIDER` | Standaard betaalprovider (`sandbox`) |
| `EVENTOS_SANDBOX_PAYMENTS` · `EVENTOS_SANDBOX_WEBHOOK_SECRET` | Sandbox aan/uit (wordt in productie altijd geweigerd) · webhookgeheim (lokaal afgeleid van `APP_KEY`) |
| `EVENTOS_PAYMENT_INTENT_TTL_MINUTES` | Hoe lang een online betaling open blijft (30) |
| `EVENTOS_RESERVATION_MAX` · `EVENTOS_RESERVATION_TTL_HOURS` | Max. offline budget per wallet in cent (5000) · geldigheid (24 u) |
