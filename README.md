# EventOS

Multi-tenant SaaS-platform voor festivals, sportclubs, verenigingen en evenementen: cashless wallets, POS, native apps en offline betalingen.

> **Status: Sprint 11 – productieklaar gemaakt, nog niet live.** Securityreview (OWASP Top 10 en API Top 10), financiële controles met een reconciliatiecommando, loadtests (57 verkopen/s, 0% fouten, na een fix van deadlocks in de ledger), een productie- en stagingstack met Docker Compose en Caddy, versleutelde back-ups met een automatische restore-test, monitoring en alerting, GDPR (export, verwijderen in de app, bewaartermijnen, toegangsregister) en handleidingen. De [go-live checklist](docs/GO-LIVE.md) somt op wat nog moet vóór productie, onder meer een echte betaalprovider. Eerder: SaaS-pakketten en white-label (Sprint 10), event experience (Sprint 9), offline betalen via een Local Server (Sprint 6–8), POS, wallets en dubbel boekhouden (Sprint 3–5), Organizer Portal en Platform Admin (Vue 3), en de native apps voor bezoekers en kassa's (Flutter).

## Snel starten

Vereisten: PHP 8.4 met Composer, MariaDB, Node 22+ met pnpm 10.

1. Backend: volg [apps/backend/README.md](apps/backend/README.md) (`composer install`, `.env`, `migrate --seed`, `storage:link`), laad de demo en start de API:

```bash
cd apps/backend && php artisan eventos:demo && php artisan serve
```

2. Frontends (in een tweede terminal, vanuit de repository-root):

```bash
pnpm install
```

```bash
pnpm dev:portal
```

```bash
pnpm dev:admin
```

| App | URL | Demo-account (wachtwoord `EventOS-demo-2027`) |
|---|---|---|
| Organizer Portal | http://localhost:5173 | `beheerder@zomerklanken.test` (ook `eventmanager@…`, `medewerker@…`, `beheerder@stadsfeesten-noord.test`) |
| Platform Admin | http://localhost:5174 | `admin@eventos.test` |
| Visitor App (Flutter) | emulator/simulator, zie [apps/visitor-app](apps/visitor-app/README.md) | `bezoeker@eventos.test` |

## Tests

| Wat | Commando |
|---|---|
| Backend (PHPUnit, echte MariaDB) | `cd apps/backend && php artisan test` |
| Frontend unit tests (Vitest) | `pnpm test` |
| Typecheck | `pnpm typecheck` |
| End-to-end (Playwright, tegen backend met demo-data) | `pnpm e2e` |
| Visitor App (Flutter) | `cd apps/visitor-app && flutter analyze && flutter test` |
| Offline protocol (Dart) | `cd packages/dart-offline && dart test` · `cd apps/local-server && dart test` |
| Offline storingssimulaties (echte stack) | `cd apps/local-server && dart run tool/simulate.dart --backend ../backend --database eventos_sim` |
| Concurrency (echte parallelle processen) | `cd apps/backend && CONCURRENCY_TESTS_REQUIRED=1 php artisan test tests/Concurrency` |
| Loadtest cloud-API (k6 in Docker) | `infra/load/run-local.sh 64 60s` |
| Loadtest Local Server en offline sync | `cd apps/local-server && dart run tool/load_offline.dart --backend ../backend --database eventos_sim` |
| Back-up en restore-test | `infra/scripts/backup.sh`, `infra/scripts/restore-test.sh` (zie [OPERATIONS.md](docs/OPERATIONS.md) §4) |

Zie [e2e/README.md](e2e/README.md) voor de end-to-end tests.

## Documentatie

| Document | Inhoud |
|---|---|
| [ARCHITECTURE.md](docs/ARCHITECTURE.md) | Overzicht: applicaties, modules, entiteiten, API-grenzen, integraties, risico's |
| [DATABASE.md](docs/DATABASE.md) | Datamodel en conventies |
| [API.md](docs/API.md) | API-grenzen, versiebeheer, idempotency |
| [SECURITY.md](docs/SECURITY.md) | Dreigingsmodel en kritieke risico's |
| [OFFLINE-PROTOCOL.md](docs/OFFLINE-PROTOCOL.md) · [simulatierapport](docs/simulations/offline-simulation-report.md) | Offline betalingsprotocol v2: Local Server, allocaties, synchronisatie, reconciliatie (Sprint 6) |
| [FINANCIAL-ARCHITECTURE.md](docs/FINANCIAL-ARCHITECTURE.md) | Immutable ledger en geldstromen |
| [EVENT-EXPERIENCE.md](docs/EVENT-EXPERIENCE.md) | Programma, artiesten, favorieten, FAQ, info, nieuws, pushmeldingen, offline bundel, meertaligheid (Sprint 9) |
| [SAAS.md](docs/SAAS.md) | Pakketten, modules, limieten, klantstatus, gebruik, facturatievoorbereiding (Sprint 10) |
| [WHITE-LABEL.md](docs/WHITE-LABEL.md) | Branding per organisatie en evenement, typografie, welkomstscherm, eigen domeinen, e-mailbranding (Sprint 10) |
| [BRANDED-APPS.md](docs/BRANDED-APPS.md) | Centrale app en eigen apps uit één codebase, build-manifest, releaseproces (Sprint 10) |
| [POS.md](docs/POS.md) · [openapi/eventos-pos.yaml](docs/openapi/eventos-pos.yaml) | Productcatalogus, verkooppunten, terminals en verkoop (Sprint 5), OpenAPI 3.1 |
| [GO-LIVE.md](docs/GO-LIVE.md) | **Go-live checklist** met de blokkerende punten (Sprint 11) |
| [OPERATIONS.md](docs/OPERATIONS.md) | Productietopologie, configuratie en secrets, monitoring, alerting, logging, back-ups, restore-test, disaster recovery (Sprint 11) |
| [SECURITY-REVIEW.md](docs/SECURITY-REVIEW.md) | OWASP Top 10, API Security Top 10, tenant-isolatie, secrets, auditlogging, dependency scanning, open bevindingen (Sprint 11) |
| [FINANCIAL-CONTROLS.md](docs/FINANCIAL-CONTROLS.md) | Betaal- en refundcontroles, reconciliatie, verschillenregister, offline reconciliatie, rapportering (Sprint 11) |
| [PERFORMANCE.md](docs/PERFORMANCE.md) | Loadtests, capaciteit, indexen, queue, offline sync (Sprint 11) |
| [GDPR.md](docs/GDPR.md) · [legal/](docs/legal/) | Verwerkingsregister, bewaartermijnen, rechten van betrokkenen, subverwerkers, toegangsregister; ontwerp-privacyverklaring en verwerkersovereenkomst (Sprint 11) |
| [manuals/](docs/manuals/) | Handleidingen: [installatie](docs/manuals/INSTALLATION.md), [demo](docs/manuals/DEMO.md), [beheerder](docs/manuals/ADMINISTRATOR.md), [organisator](docs/manuals/ORGANIZER.md), [kassa](docs/manuals/POS.md), [Local Server](docs/manuals/LOCAL-SERVER.md), [deployment](docs/manuals/DEPLOYMENT.md) |
| [MULTI-TENANCY.md](docs/MULTI-TENANCY.md) | Tenant-isolatie en white-label |
| [DEPLOYMENT.md](docs/DEPLOYMENT.md) | Omgevingen, infrastructuur, CI/CD |
| [MODULE-DEPENDENCIES.md](docs/MODULE-DEPENDENCIES.md) | Afhankelijkhedendiagram |
| [INTEGRATIONS.md](docs/INTEGRATIONS.md) | Externe integraties |
| [adr/](docs/adr/) | Architectuurbeslissingen |

## Repositorystructuur

```
apps/       backend · organizer-portal · platform-admin · visitor-app · pos-app · local-server
packages/   api-contracts · web-core (API-client, types, opmaak) · web-ui (Vue-componenten) · dart-core · dart-offline
e2e/        Playwright end-to-end tests (portal + admin)
infra/      docker · caddy · compose · scripts (back-up/restore) · load (k6)
docs/       architectuur + ADR's
```
