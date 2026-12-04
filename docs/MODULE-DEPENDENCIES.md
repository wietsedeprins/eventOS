# EventOS – Afhankelijkhedendiagram

> Status: **Voorstel Sprint 0** · Afgedwongen met `deptrac` in CI

## 1. Regels

- Pijl `A --> B` betekent: **A mag de publieke `Contracts/` van B gebruiken** (synchroon). Omgekeerd niet.
- Gestippelde pijl `A -.-> B`: A reageert **asynchroon** op domein-events van B (via outbox/queue). Dat creëert geen code-afhankelijkheid op B's interne klassen, alleen op B's event-contracten.
- Geen cycli. Shared Kernel mag door iedereen gebruikt worden en hangt van niemand af.
- `Ledger` hangt van **geen enkele** domeinmodule af: het kent alleen rekeningen, boekingen en bronverwijzingen.

## 2. Backend-modules

```mermaid
flowchart TB
    SK[M0 Shared Kernel]

    IAM[M1 Identity & Access]
    TEN[M2 Tenancy]
    EVT[M3 Events]
    CAT[M4 Catalog]
    DEV[M5 Devices]
    POS[M6 POS]
    WAL[M7 Wallet]
    LED[M8 Ledger]
    PAY[M9 Payments]
    SET[M10 Settlement]
    SYN[M11 Offline Sync]
    REP[M12 Reporting]
    BIL[M13 Billing]
    NOT[M14 Notifications]
    WHK[M15 Webhooks]
    AUD[M16 Audit]
    INT[M17 Integrations]

    TEN --> IAM
    EVT --> TEN
    CAT --> EVT
    DEV --> EVT
    WAL --> EVT
    WAL --> LED
    POS --> CAT
    POS --> DEV
    POS --> WAL
    POS --> LED
    PAY --> WAL
    PAY --> LED
    PAY --> TEN
    SYN --> DEV
    SYN --> POS
    SYN --> WAL
    SET --> LED
    SET --> PAY
    SET --> EVT
    BIL --> TEN
    BIL --> SET
    INT --> WAL
    INT --> EVT

    POS -.-> REP
    LED -.-> REP
    WAL -.-> NOT
    PAY -.-> NOT
    IAM -.-> NOT
    LED -.-> WHK
    POS -.-> WHK
    PAY -.-> WHK
    IAM -.-> AUD
    TEN -.-> AUD
    WAL -.-> AUD
    PAY -.-> AUD
    LED -.-> AUD
    DEV -.-> AUD
    SET -.-> INT
    POS -.-> INT
```

*(Alle modules hangen af van M0 Shared Kernel; die pijlen zijn weggelaten voor leesbaarheid.)*

## 3. Afhankelijkheidsmatrix

Rij gebruikt kolom (S = synchroon via Contracts, E = asynchroon via events).

| ↓ gebruikt → | IAM | TEN | EVT | CAT | DEV | POS | WAL | LED | PAY | SET |
|---|---|---|---|---|---|---|---|---|---|---|
| **TEN** | S | | | | | | | | | |
| **EVT** | | S | | | | | | | | |
| **CAT** | | | S | | | | | | | |
| **DEV** | | | S | | | | | | | |
| **WAL** | | | S | | | | | S | | |
| **POS** | | | | S | S | | S | S | | |
| **PAY** | | S | | | | | S | S | | |
| **SYN** | | | | | S | S | S | | | |
| **SET** | | | S | | | | | S | S | |
| **BIL** | | S | | | | | | | | S |
| **REP** | | | | | | E | | E | | |
| **NOT** | E | | | | | | E | | E | |
| **WHK** | | | | | | E | | E | E | |
| **AUD** | E | E | | | E | | E | E | E | |
| **INT** | | | S | | | E | S | | | E |

## 4. Applicaties en gedeelde pakketten

```mermaid
flowchart LR
    subgraph Apps
        BE[apps/backend]
        OP[apps/organizer-portal]
        PA[apps/platform-admin]
        VA[apps/visitor-app]
        PO[apps/pos-app]
        LS[apps/local-server]
    end

    subgraph Packages
        AC[packages/api-contracts<br/>OpenAPI]
        WC[packages/web-core]
        WU[packages/web-ui]
        DC[packages/dart-core]
        DO[packages/dart-offline]
    end

    BE -->|implementeert| AC
    WC -->|gegenereerd uit| AC
    DC -->|gegenereerd uit| AC
    OP --> WC
    OP --> WU
    PA --> WC
    PA --> WU
    VA --> DC
    PO --> DC
    PO --> DO
    LS --> DC
    LS --> DO
    DO --> DC

    PO -->|/local/v1| LS
    PO -->|/api/v1/device, /sync| BE
    LS -->|/api/v1/sync, /device| BE
    VA -->|/api/v1/visitor, /public| BE
    OP -->|/api/v1/organizer| BE
    PA -->|/api/v1/admin| BE
```

Regels:
- `platform-admin` en `organizer-portal` delen **geen** auth-state of routes; enkel generieke UI- en API-clientcode.
- `dart-offline` is de **enige** implementatie van envelope-formaat, canonicalisatie, hashing en signatuur aan clientzijde; de backend heeft een PHP-implementatie die tegen gedeelde testvectoren (`packages/api-contracts/offline/test-vectors/`) wordt getest.

## 5. Handhaving

- `apps/backend/deptrac.yaml`: één layer per module (`Contracts` publiek, rest privé) + ruleset zoals §3.
- CI faalt bij een nieuwe, niet-toegestane afhankelijkheid.
- Een nieuwe afhankelijkheid tussen modules vereist een update van dit document (review).
