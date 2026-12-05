# EventOS – Securityreview (Sprint 11)

> Uitgevoerd op 5 december 2026 op de codebase van Sprint 11. Dit is een interne review door het ontwikkelteam. **Een onafhankelijke penetratietest is vereist vóór go-live** (zie [GO-LIVE.md](GO-LIVE.md)). Het dreigingsmodel staat in [SECURITY.md](SECURITY.md).

## 1. Samenvatting

| Gebied | Oordeel | Open punten |
|---|---|---|
| Tenant-isolatie | Sterk: vier lagen, expliciet getest | – |
| Authenticatie | Goed | **Geen tweestapsverificatie** voor beheerders (§3, S-1) |
| Autorisatie | Goed: rechten per organisatie en per evenement, policies op elke route | – |
| Financiële integriteit | Sterk: append-only, hash-chain, idempotentie, concurrency getest | – |
| Secrets | Goed: buiten images en git, gitleaks in CI | Rotatieprocedure oefenen (S-3) |
| Auditlogging | Sterk: append-only in de database | – |
| Dependencies | Geen gekende kwetsbaarheden in productiecode | 4 matige advisories in testtooling (S-4) |
| Infrastructuur | Goed: read-only containers, niet-root, intern datanetwerk | Externe pentest (S-2) |

**Bevindingen die in Sprint 11 zijn opgelost**

- Deadlocks in de ledger onder gelijktijdige verkopen gaven HTTP 500. Dat was geen datalek, maar wel beschikbaarheid ([PERFORMANCE.md](PERFORMANCE.md) §2).
- De Caddy-configuratie stuurde platformhosts via het on-demand pad, waardoor ze geen certificaat kregen. De admin-host was niet afgeschermd. Het cache-header van de assets werd overschreven.
- De auditlog blokkeerde de IP-minimalisatie die GDPR vereist. Er is nu een smalle uitzondering in de trigger: alleen `ip` en `user_agent` mogen naar NULL, en alle andere kolommen moeten ongewijzigd blijven.
- Een lege retentie-instelling betekende "0 maanden", waardoor bezoekers onmiddellijk geanonimiseerd zouden worden. Nu geldt een minimum van 6 maanden en weigert het commando een te lage waarde.
- De restore-test zou vanaf de herstelde kopie de betaalprovider contacteren. Daarvoor is een apart reconciliatiecommando gekomen dat de provider niet contacteert.

## 2. OWASP Top 10 (2021)

| Risico | Maatregelen in EventOS | Bewijs |
|---|---|---|
| **A01 Broken Access Control** | Tenant-isolatie in vier lagen (§4). Policies (`Gate::authorize`) op elke organizer-route. Rechten per evenement. Objecten van een andere organisatie geven **404** (niet 403), dus hun bestaan lekt niet. Platform Admin vereist de vlag `is_platform_admin` plus een IP-allowlist | `tests/Feature/Security/TenantIsolationTest.php` (11 aanvalsscenario's), `test_every_tenant_route_is_protected_by_the_tenant_middleware`, tests per module |
| **A02 Cryptographic Failures** | TLS overal (HSTS 1 jaar). Wachtwoorden met bcrypt. Tokens gehasht (Sanctum, SHA-256). Offline: Ed25519-handtekeningen en mTLS met een site-CA. Back-ups met age. Geen kaartgegevens | `SharedTestVectorsTest`, OFFLINE-PROTOCOL |
| **A03 Injection** | Alleen Eloquent en query builder met bindings. Identifiers worden vooraf gevalideerd (UUID-vorm). Domeinnamen en databasenamen in de scripts gaan door een whitelist-regex | `test_malformed_identifiers_are_rejected_without_hitting_the_database` |
| **A04 Insecure Design** | Dreigingsmodel ([SECURITY.md](SECURITY.md)). Offline betalen alleen tegen vooraf gereserveerde budgetten ([ADR-0007](adr/0007-offline-payments-only-against-reserved-allocations.md)). Geen automatische correctie van financiële verschillen ([ADR-0009](adr/0009-no-automatic-correction-of-financial-differences.md)). Geen onveilige fallback: zonder Local Server verkoopt de kassa niet | Storingssimulaties |
| **A05 Security Misconfiguration** | `eventos:launch:check` als deploy-gate (debug, https, cookies, sandbox, sleutels, …). Securityheaders op de API (CSP `default-src 'none'`, `X-Frame-Options DENY`, `nosniff`, `Referrer-Policy no-referrer`, `Permissions-Policy`) en op de SPA's (CSP, HSTS). Foutmeldingen zonder details buiten debugmodus | `test_security_headers_are_set`, `test_internal_errors_do_not_leak_details_outside_debug_mode`, `OperationsTest` |
| **A06 Vulnerable Components** | `composer audit`, `pnpm audit --prod` (blokkerend), OSV-scanner voor de Dart-lockfiles, Dependabot en een wekelijkse run | `.github/workflows/security.yml`, §7 |
| **A07 Identification & Authentication Failures** | Rate limits op login (5/min per e-mail+IP, 30/min per IP), wachtwoordreset, registratie en kassa-PIN. Wachtwoorden: minimaal 12 tekens, met letters en cijfers, en in productie gecontroleerd tegen gelekte wachtwoorden. Sessiecookies `secure`, `httpOnly` en `SameSite`. Bezoekerstokens van 15 min met roterende refresh-tokens (60 dagen, hergebruik trekt de hele familie in). Kassa-PIN met bcrypt en blokkering na herhaalde fouten | Auth-tests. **Open: S-1 (MFA)** |
| **A08 Software & Data Integrity Failures** | Ledger en auditlog append-only via databasetriggers. Hash-chain per organisatie. Ondertekende webhooks met replaybescherming. Ondertekende configuratie en allocaties voor Local Servers. Immutable image-tags (`EVENTOS_VERSION` verplicht) | `test_audit_logs_are_append_only_in_the_database`, `ReconciliationTest` |
| **A09 Security Logging & Monitoring Failures** | Auditlog voor elke beheer- en geldactie (actor, IP, user agent, request-id). Toegangsregister voor persoonsgegevens. Health endpoint met heartbeats. Kritieke logs naar Slack | [OPERATIONS.md](OPERATIONS.md) §3, `PrivacyTest` |
| **A10 SSRF** | De backend haalt geen door gebruikers opgegeven URL's op. Domeinverificatie gebruikt alleen een DNS-TXT-lookup. De TLS-ask van Caddy gaat naar localhost met een token | `DomainTest` |

## 3. OWASP API Security Top 10 (2023)

| Risico | Maatregelen |
|---|---|
| **API1 BOLA** | Elk object wordt opgezocht binnen de tenant-scope én het evenement uit de route. Publieke ID's zijn UUID's, interne ID's worden nooit getoond (`test_internal_ids_are_never_exposed`). Bezoekers zien alleen hun eigen wallets |
| **API2 Broken Authentication** | Zie A07. Tokens hebben een vervaldatum (`eventos.token_ttl_minutes`). De cloudtoken van de POS-beheerder wordt na het registreren van een toestel ingetrokken |
| **API3 Broken Object Property Level Authorization** | API Resources met expliciete velden. `$fillable`/`$guarded` beschermen bevoorrechte attributen (`test_privileged_user_attributes_cannot_be_mass_assigned`). `organization_id` in de payload wordt genegeerd (`test_tenant_ids_in_payloads_are_ignored`) en is onveranderlijk |
| **API4 Unrestricted Resource Consumption** | Benoemde rate limits per eindpunt (16 limiters: api 240/min per gebruiker, login, webhooks, edge, privacy-export 5/u, …). Paginering met een maximum. Uploads met beperkte grootte en type. Pushmeldingen gelimiteerd per evenement per uur |
| **API5 Broken Function Level Authorization** | Admin-routes achter `EnsurePlatformAdmin` (IP-allowlist) en een aparte host. Rechten per rol, gesynchroniseerd uit code (`eventos:sync-roles`) |
| **API6 Unrestricted Access to Sensitive Business Flows** | `Idempotency-Key` verplicht bij geldbewegingen. Verwacht totaal bij verkoop. Limiet op opwaarderingen door bezoekers (`visitor-wallet-write` 20/min) |
| **API7 SSRF** | Zie A10 |
| **API8 Security Misconfiguration** | Zie A05. Portal en Admin praten **same-origin** met de API (Caddy stuurt `/api/*` en `/sanctum/*` op hun eigen host door), zodat sessiecookies nooit cross-origin meegaan. CORS staat open (`*`), maar zonder credentials (`supports_credentials=false`): een andere website kan zo geen sessie misbruiken. Problem Details (RFC 9457) met request-id, zonder stacktraces |
| **API9 Improper Inventory Management** | Versie in het pad (`/api/v1`). OpenAPI voor de POS-API. [API.md](API.md) is bijgewerkt in Sprint 11. Staging en productie zijn strikt gescheiden |
| **API10 Unsafe Consumption of APIs** | Antwoorden van de betaalprovider worden gevalideerd (bedrag, valuta, status). Bij een afwijking volgt `requires_review` en wordt niets geboekt. Webhooks worden alleen verwerkt na handtekeningcontrole |

## 4. Tenant-isolatie

"Een gebruiker mag nooit gegevens van een andere organisatie raadplegen of wijzigen."

| Laag | Mechanisme |
|---|---|
| 1. Route | Elke tenantroute loopt via de tenant-middleware, die het lidmaatschap controleert. Een test faalt als een nieuwe route die middleware mist |
| 2. Applicatie | `TenantContext` met een global scope op elk tenantmodel. Zonder context faalt een query (geen stille "alles"). De context kan niet naar een andere organisatie worden omgezet en lekt niet tussen requests |
| 3. Database | Samengestelde foreign keys `(organization_id, id)`: een rij kan alleen verwijzen naar een rij van dezelfde organisatie. `organization_id` is onveranderlijk |
| 4. Resultaat | 404 voor objecten van een andere organisatie. Lijsten bevatten alleen eigen data. De auditlog per organisatie bevat alleen eigen regels |

Expliciet getest in:

- **Basis:** `TenantIsolationTest`, `DatabaseIsolationTest`.
- **Per module:**
  - wallets en rapporten;
  - POS en catalogus;
  - Edge: allocaties, toestellen en quarantaine;
  - verschillenregister;
  - Experience-content;
  - branding en domeinen: "Een organisator mag nooit gegevens of branding van een andere organisator kunnen wijzigen";
  - branded apps;
  - toegangsregister (Sprint 11).

## 5. Secrets management

| Secret | Opslag | Rotatie |
|---|---|---|
| `APP_KEY` | `backend.env` (600) + kluis | Gepland met `APP_PREVIOUS_KEYS`: oude sleutel als vorige zetten, nieuwe sleutel actief, herstart |
| DB- en Redis-wachtwoorden | `infra/compose/.env` (600) + kluis | Nieuw wachtwoord zetten (`ALTER USER`), env aanpassen, herstart |
| Snapshot-signeersleutel (offline) | `backend.env` + kluis | Nieuwe sleutel, daarna nieuwe configuratie naar alle Local Servers. Niet tijdens een lopend evenement |
| Betaalprovider (API-sleutel, webhookgeheim) | `backend.env` | Via het dashboard van de provider. Het webhookgeheim tijdelijk dubbel |
| Health-token, TLS-ask-token | `backend.env`, `.env` | Vrij te wisselen; monitor en Caddy aanpassen |
| Back-upsleutel (privé, age) | **Alleen in de kluis** (en op de restore-host) | Nieuwe sleutel; oude bewaren zolang er back-ups mee bestaan (35 dagen) |
| FCM-serviceaccount | Bestand buiten de image, alleen-lezen gemount | Via Google Cloud |

Gitleaks scant elke push en PR (`.gitleaks.toml`), en de images bevatten geen `.env` (`.dockerignore`). **S-3:** de rotatie van `APP_KEY` en van de signeersleutel is nog niet geoefend. Doe dat één keer op staging vóór go-live.

## 6. Auditlogging

- `audit_logs` bevat actor (gebruiker, bezoeker, systeem of Local Server), actie, onderwerp, organisatie, IP, user agent, request-id en context zonder geheimen.
- Een databasetrigger maakt de tabel **append-only**. De enige toegestane wijziging is het leegmaken van `ip` en `user_agent` na 12 maanden (GDPR-minimalisatie). Ook die uitzondering is getest.
- Organisatoren zien hun eigen auditlog (Portal → Activiteit, recht `audit.view`), platformbeheerders alles.
- Het toegangsregister voor persoonsgegevens (`personal_data_access_logs`) staat los van de auditlog; zie [GDPR.md](GDPR.md) §6.

## 7. Dependency scanning

| Ecosysteem | Tool | Resultaat op 5 december 2026 |
|---|---|---|
| PHP (Composer) | `composer audit --locked` | Geen advisories |
| JS, productie (Portal, Admin) | `pnpm audit --prod` (blokkerend) | Geen kwetsbaarheden |
| JS, alle dependencies | `pnpm audit` (rapporterend) | 4× matig: `minimatch` en `glob` via `@vue/test-utils` → `js-beautify`. Alleen testtooling, niet in de gebouwde SPA's: **aanvaard (S-4)**, opvolgen via Dependabot |
| Dart (visitor-app, pos-app, local-server, packages) | OSV-scanner op `pubspec.lock` | In CI |
| Docker-basisimages | Dependabot (`docker`) | In CI |
| Secrets | gitleaks | In CI (niet lokaal uitgevoerd in deze sprint) |

## 8. Open bevindingen

| ID | Ernst | Bevinding | Aanbeveling | Blokkeert go-live? |
|---|---|---|---|---|
| **S-1** | Hoog | Geen tweestapsverificatie (MFA) voor organisatiebeheerders en platformbeheerders | TOTP of WebAuthn verplicht voor platformbeheerders en organisatiebeheerders. Tot dan: de IP-allowlist voor de Admin en sterke wachtwoorden | Ja voor platformbeheerders, tenzij de IP-allowlist actief is en het risico formeel is aanvaard |
| **S-2** | Hoog | Geen onafhankelijke penetratietest | Externe pentest op staging (API, Portal, Admin, Local Server, apps) | **Ja** |
| **S-3** | Middel | Rotatie van `APP_KEY` en de signeersleutel niet geoefend | Eén keer oefenen op staging en het verloop noteren | Nee, wel vóór het eerste grote evenement |
| **S-4** | Laag | Matige advisories in testtooling | Opvolgen via Dependabot | Nee |
| **S-5** | Laag | De e-mail van een geanonimiseerde bezoeker (`…@invalid.eventos`) blijft uniek per account, maar bevat geen persoonsgegevens | Geen actie | Nee |
