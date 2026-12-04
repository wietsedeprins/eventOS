# ADR-0006 – Monorepo

**Status:** Voorgesteld · 2026-12-04

## Beslissing
Eén repository met `apps/`, `packages/`, `infra/`, `docs/`. Tooling: Composer (backend), pnpm workspaces (Vue-apps en TS-pakketten), Melos (Dart/Flutter). OpenAPI-contracten in `packages/api-contracts` zijn bron van waarheid; clients worden gegenereerd. CI bouwt alleen wat gewijzigd is (path filters).

## Gevolgen
+ Atomische wijzigingen over contract, backend en clients heen.
− CI moet slim filteren om bouwtijden te beperken.
