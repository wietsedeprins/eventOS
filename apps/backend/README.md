# EventOS Backend API

Laravel 13 · PHP 8.4 · MariaDB · Redis · Sanctum. Modulaire monolith volgens [docs/ARCHITECTURE.md](../../docs/ARCHITECTURE.md).

> **Status: Sprint 1 – multi-tenant foundation.** Authenticatie, organisaties, leden, uitnodigingen, rollen en rechten, events, abonnementen, auditlog en Platform Admin.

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

Een Platform Superadmin kan **alleen** via de console worden aangemaakt (nooit via de API):

```bash
php artisan eventos:platform-admin ops@example.com
```

## Tests

De tests draaien tegen een **echte MariaDB** (`eventos_testing`, zie `phpunit.xml`), omdat ze samengestelde foreign keys, gegenereerde kolommen en triggers controleren die SQLite niet ondersteunt.

```bash
php artisan test
```

| Suite | Inhoud |
|---|---|
| `tests/Feature/Auth` | Registratie, login/logout, token-expiratie, rate limiting, wachtwoordherstel, wachtwoord wijzigen |
| `tests/Feature/Organizations` | Organisaties, meerdere organisaties per gebruiker, leden, laatste-beheerder-regel, uitnodigingen, organisatiestatussen |
| `tests/Feature/Events` | Events, zichtbaarheid per rol, statusmachine, event-teams |
| `tests/Feature/Admin` | Platform Admin-grens, plannen, abonnementen, gebruikers deactiveren, console-command |
| `tests/Feature/Security` | **Tenantgrenzen**: elke tenant-route wordt automatisch aangevallen vanuit een andere organisatie; DB-constraints, append-only audit, foutformaat |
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

Elke module heeft `Models`, `Http` (Controllers, Requests, Resources), `Database/Migrations` en waar nodig `Actions`, `Policies`, `Enums`.

## Tenant-isolatie (hoe het werkt)

1. Route `organizations/{organization}/…` → middleware `tenant` (`ResolveOrganization`) zoekt de organisatie op **UUID**, controleert het lidmaatschap van de ingelogde gebruiker en bindt de `TenantContext`. Geen lid → **404** (het bestaan van de organisatie wordt niet prijsgegeven).
2. Die middleware draait vóór route model binding (middleware-prioriteit in `bootstrap/app.php`), zodat `{event}`, `{member}`, … al binnen de tenant-scope worden opgezocht.
3. Tenant-modellen (`Membership`, `Invitation`, `Event`, `EventUser`, `Subscription`) gebruiken `BelongsToOrganization`: elke query krijgt `WHERE organization_id = ?`; zonder context wordt een **exception** gegooid; `organization_id` wordt automatisch gezet en is onwijzigbaar. Cross-tenant code moet expliciet `Model::acrossTenants()` gebruiken.
4. Samengestelde foreign keys (`event_users (organization_id, event_id) → events`, `(organization_id, user_id) → organization_user`) laten de database zelf kruisverwijzingen weigeren.
5. Policies controleren rechten altijd via het lidmaatschap in de `TenantContext`.
6. De context wordt na elk request gewist (veilig voor long-running workers).

Status van de organisatie: `pending` en `active` volledig bruikbaar; `suspended` alleen lezen; `closed` alleen het organisatierecord zelf.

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
| * | `/admin/organizations[/{org}[/status\|/subscriptions]]` · `/admin/plans` · `/admin/users` · `/admin/audit-logs` | Platform Superadmin |

## Configuratie

| Variabele | Betekenis |
|---|---|
| `EVENTOS_PORTAL_URL` | Basis-URL voor links in e-mails (uitnodiging, wachtwoordherstel) |
| `EVENTOS_TOKEN_TTL_MINUTES` | Levensduur van API-tokens (standaard 720) |
| `EVENTOS_ADMIN_IP_ALLOWLIST` | Komma-gescheiden IP's/CIDR's voor de admin-grens (verplicht in productie) |
| `HASH_DRIVER` | `argon2id` (tests gebruiken bcrypt voor snelheid) |
