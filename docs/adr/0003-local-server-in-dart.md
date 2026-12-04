# ADR-0003 – Local Server in Dart

**Status:** Voorgesteld · 2026-12-04

## Context
Op festivals valt internet regelmatig weg. Toestellen moeten onderling saldo's en blocklists kunnen delen. Het offline protocol (envelopes, canonicalisatie, signaturen, hash-chain, SQLite) moet foutloos identiek zijn op POS en Local Server.

## Beslissing
De Local Server wordt een Dart-applicatie (`shelf`, SQLite) die het pakket `packages/dart-offline` deelt met de POS App, gecompileerd tot één native binary of Docker-image. De Local Server is nooit financiële bron van waarheid; het cloud-ledger is dat.

## Alternatieven
- Laravel-light op de LS: hergebruik van PHP-domeincode, maar zware runtime, dubbele protocolimplementatie aan clientzijde blijft nodig.
- Go: performant, maar derde taal in het team.

## Gevolgen
+ Eén client-implementatie van het protocol; kleine footprint; eenvoudige installatie.
− De backend (PHP) moet dezelfde canonicalisatie/verificatie implementeren → gedeelde testvectoren verplicht.
