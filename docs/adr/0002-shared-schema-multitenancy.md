# ADR-0002 – Shared-schema multi-tenancy

**Status:** Voorgesteld · 2026-12-04

## Context
Honderden tenants met sterk wisselend volume; migraties en operationele eenvoud zijn belangrijk. MariaDB kent geen row-level security.

## Beslissing
Eén database, gedeeld schema, `tenant_id` op elke tenant-tabel. Isolatie via `TenantContext`, falende global scopes, samengestelde FK's `(tenant_id, id)`, tenant-scoped route binding, isolatietests en statische analyse. Optie behouden om grote tenants naar een dedicated cluster te routeren.

## Gevolgen
+ Eén migratiepad, efficiënt resourcegebruik, eenvoudige platformrapportage.
− Een bug in scoping kan data lekken → meerdere onafhankelijke verdedigingslagen verplicht.
