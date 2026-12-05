# EventOS

Multi-tenant SaaS-platform voor festivals, sportclubs, verenigingen en evenementen: cashless wallets, POS, native apps en offline betalingen.

> **Status: Sprint 9 – Event experience.** De bezoekersapp toont per evenement programma, artiesten, favorieten, nieuws, FAQ, praktische info en contact, ook offline en zonder account, met pushmeldingen, meertaligheid (nl/en/fr) en branding per evenement; organisatoren beheren alles in de Organizer Portal. Eerder: een Local Server (Dart, SQLite, HTTPS met mTLS) autoriseert walletbetalingen in het LAN, ook zonder internet, uitsluitend tegen vooraf door de cloud gereserveerde en ondertekende offline budgetten; met synchronisatie, conflictafhandeling, afrekening en geautomatiseerde storingssimulaties. Daarnaast: backend (Laravel 13, multi-tenant) met dubbel boekhouden, wallets, productcatalogus met prijshistoriek, verkooppunten met terminals en kassatoewijzingen, verkoop met walletbetaling, refunds, walletblokkering, offline budgetten, financiële rapporten en reconciliatie, en een verwisselbare betaalprovider (sandbox met ondertekende webhooks). Organizer Portal en Platform Admin (Vue 3, TypeScript, Tailwind CSS) en de native bezoekersapp voor iOS en Android (Flutter), met een werkende demo-organisatie en demobezoeker.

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
infra/      docker · nginx · compose · scripts
docs/       architectuur + ADR's
```
