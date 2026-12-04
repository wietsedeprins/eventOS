# EventOS

Multi-tenant SaaS-platform voor festivals, sportclubs, verenigingen en evenementen: cashless wallets, POS, native apps en offline betalingen.

> **Status: Sprint 0 – architectuur ter goedkeuring.** Er is nog geen applicatiecode.

## Documentatie

| Document | Inhoud |
|---|---|
| [ARCHITECTURE.md](docs/ARCHITECTURE.md) | Overzicht: applicaties, modules, entiteiten, API-grenzen, integraties, risico's |
| [DATABASE.md](docs/DATABASE.md) | Datamodel en conventies |
| [API.md](docs/API.md) | API-grenzen, versiebeheer, idempotency |
| [SECURITY.md](docs/SECURITY.md) | Dreigingsmodel en kritieke risico's |
| [OFFLINE-PROTOCOL.md](docs/OFFLINE-PROTOCOL.md) | Offline-first POS en synchronisatie |
| [FINANCIAL-ARCHITECTURE.md](docs/FINANCIAL-ARCHITECTURE.md) | Immutable ledger en geldstromen |
| [MULTI-TENANCY.md](docs/MULTI-TENANCY.md) | Tenant-isolatie en white-label |
| [DEPLOYMENT.md](docs/DEPLOYMENT.md) | Omgevingen, infrastructuur, CI/CD |
| [MODULE-DEPENDENCIES.md](docs/MODULE-DEPENDENCIES.md) | Afhankelijkhedendiagram |
| [INTEGRATIONS.md](docs/INTEGRATIONS.md) | Externe integraties |
| [adr/](docs/adr/) | Architectuurbeslissingen |

## Repositorystructuur

```
apps/       backend · organizer-portal · platform-admin · visitor-app · pos-app · local-server
packages/   api-contracts · web-core · web-ui · dart-core · dart-offline
infra/      docker · nginx · compose · scripts
docs/       architectuur + ADR's
```
