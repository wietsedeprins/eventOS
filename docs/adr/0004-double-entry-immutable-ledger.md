# ADR-0004 – Dubbel boekhouden met immutable ledger

**Status:** Voorgesteld · 2026-12-04

## Beslissing
Alle financiële mutaties zijn `journal_entries` met gebalanceerde `ledger_postings`, uitsluitend geschreven door `LedgerService`. Tabellen zijn append-only (DB-rechten + triggers), gekoppeld in een SHA-256 hash-chain per tenant met periodieke externe ankers. Saldi zijn herberekenbare projecties. Bedragen in integer minor units.

## Gevolgen
+ Volledige audit trail, eenvoudige reconciliatie, tamper-evidence.
− Correcties vragen tegenboekingen (meer werk in UI/processen).
− Hash-chain-head is serialisatiepunt → eventueel ketens per (tenant, event) (te valideren met loadtest).
