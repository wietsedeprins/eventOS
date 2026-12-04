# ADR-0001 – Modulaire monolith in Laravel

**Status:** Voorgesteld · 2026-12-04

## Context
Klein team, MVP, sterke consistentie-eisen rond geld. Microservices brengen gedistribueerde transacties, extra infrastructuur en operationele last mee.

## Beslissing
Eén Laravel-applicatie, opgedeeld in modules (`src/Modules/*`) met publieke `Contracts/`, domein-events via een transactional outbox en grenzen afgedwongen met deptrac. Meerdere procestypes (api, worker, sync-ingest, scheduler) uit hetzelfde image.

## Gevolgen
+ ACID-transacties over Wallet/Ledger/POS heen; eenvoudige deploy en debugging.
+ Modules kunnen later losgetrokken worden (contracten en events bestaan al).
− Discipline nodig om grenzen te bewaken (CI-handhaving).
− Eén schaaleenheid; opgevangen door horizontale app-servers en aparte worker-pools.
