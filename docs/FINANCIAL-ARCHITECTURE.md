# EventOS – Financiële architectuur

> Status: **Voorstel Sprint 0** · Eigenaar: module `Ledger` (M8) met `Wallet`, `Payments`, `Settlement`

## 1. Principes

1. **Dubbel boekhouden.** Elke financiële gebeurtenis is een `journal_entry` met ≥ 2 `ledger_postings`; Σ debet = Σ credit.
2. **Immutable.** Boekingen worden nooit gewijzigd of verwijderd. Correcties zijn nieuwe boekingen (tegenboeking `reverses_entry_id` + nieuwe juiste boeking).
3. **Eén schrijfpad.** Alleen de `Ledger`-module schrijft postings, via `LedgerService::post(JournalEntryDraft)`. Andere modules leveren een draft aan; saldo's worden nergens anders gemuteerd.
4. **Saldo = projectie.** `wallet_balances` is een cache die in dezelfde DB-transactie wordt bijgewerkt en op elk moment uit het ledger herberekend kan worden.
5. **Integer geld.** Minor units als `BIGINT`, valuta per event. Afronding uitsluitend op gedefinieerde punten (btw-berekening per lijn, *half-even*), nooit op saldi.
6. **Herleidbaarheid.** Elke entry verwijst naar zijn bron (`source_type`, `source_uuid`) — bv. `offline_transaction`, `payment_intent`, `refund` — en naar de actor.
7. **Tamper-evidence.** Hash-chain per tenant; periodieke ankers extern opgeslagen.
8. **EventOS houdt geen klantgeld** (zie §6 en ADR-0005).

## 2. Rekeningschema (per tenant, per event waar relevant)

| Code | Rekening | Type | Normale kant | Betekenis |
|---|---|---|---|---|
| `1100` | PSP-clearing | Activa | Debet | Online opwaarderingen ontvangen bij PSP, nog niet uitbetaald |
| `1110` | PSP-terminal-clearing | Activa | Debet | Kaartbetalingen aan POS |
| `1200` | Kas per verkooppunt/shift | Activa | Debet | Cash in kaslades |
| `1300` | Te ontvangen schulden bezoekers | Activa | Debet | Negatieve wallet-saldi (overdraft) |
| `2100.{wallet}` | Wallet-tegoed bezoeker | Passiva | Credit | Verplichting t.o.v. bezoeker (één subrekening per wallet) |
| `2110.{wallet}` | Offline-reservering | Passiva | Credit | Gereserveerd voor offline-voucher |
| `2200` | Statiegeld-verplichting | Passiva | Credit | Uitstaand statiegeld (bekers) |
| `2300` | Terug te betalen tegoed | Passiva | Credit | Goedgekeurde, nog niet uitgevoerde refunds |
| `2400` | Te betalen btw | Passiva | Credit | Btw op omzet |
| `2500` | Te betalen platformfees | Passiva | Credit | Fees die EventOS inhoudt |
| `2600` | Te betalen aan vendors | Passiva | Credit | Omzet van externe standhouders |
| `4000.{pos}` | Omzet per verkooppunt | Opbrengst | Credit | Netto-omzet (excl. btw) |
| `4800` | Breakage | Opbrengst | Credit | Niet-teruggevraagd tegoed na refund-periode (fiscaal te valideren) |
| `4900` | Refund-/administratiekosten | Opbrengst | Credit | Kosten aangerekend bij terugbetaling |
| `6100` | PSP-kosten | Kosten | Debet | Transactiekosten PSP |
| `6200` | Oninbare schulden | Kosten | Debet | Afgeschreven overdrafts |
| `6300` | Platformkosten EventOS | Kosten | Debet | Transactie- en eventfees van EventOS |
| `9000` | Tussenrekening/correcties | — | — | Alleen via vier-ogen-correctie |

Platformkant (EventOS' eigen boeken, aparte "platform-tenant"): `Fee-opbrengst`, `Te ontvangen van PSP`. Zo blijft de scheiding tussen geld van de organisator en omzet van EventOS expliciet.

## 3. Boekingen per gebeurtenis

### 3.1 Online opwaardering € 20 (PSP-fee € 0,29, gedragen door organisator)
| Rekening | Debet | Credit |
|---|---:|---:|
| 1100 PSP-clearing | 1971 | |
| 6100 PSP-kosten | 29 | |
| 2100.W Wallet | | 2000 |

Geboekt pas na **geverifieerde** betaalstatus (webhook + bevestiging via PSP-API), niet op basis van de redirect.

### 3.2 Verkoop met wallet: 2 pintjes à € 3,50 + 2 bekers statiegeld à € 1,00 (btw 21 % inbegrepen)
| Rekening | Debet | Credit |
|---|---:|---:|
| 2100.W Wallet | 900 | |
| 4000.P Omzet (700 / 1,21) | | 579 |
| 2400 Btw | | 121 |
| 2200 Statiegeld | | 200 |

### 3.3 Statiegeld-retour (1 beker) op wallet
| Rekening | Debet | Credit |
|---|---:|---:|
| 2200 Statiegeld | 100 | |
| 2100.W Wallet | | 100 |

### 3.4 Cash-opwaardering € 10 aan opwaardeerpunt
| Rekening | Debet | Credit |
|---|---:|---:|
| 1200 Kas (shift S) | 1000 | |
| 2100.W Wallet | | 1000 |

### 3.5 Void van verkoop 3.2
Exacte tegenboeking van 3.2 met `reverses_entry_id`. Vereist permissie `pos.void`, binnen tijdslimiet (instelbaar, bv. 5 min) of met manager-PIN.

### 3.6 Overdraft na offline-sync (wallet had € 3, verkoop € 9)
| Rekening | Debet | Credit |
|---|---:|---:|
| 2100.W Wallet | 300 | |
| 1300 Te ontvangen van bezoeker | 600 | |
| 4000/2400/2200 (zoals verkoop) | | 900 |

De wallet wordt geblokkeerd; een volgende opwaardering zuivert eerst 1300 aan.

### 3.7 Refund van restsaldo € 12,50 (refund-kost € 1,00)
1. Aanvraag goedgekeurd: Debet 2100.W 1250 → Credit 2300 1150, Credit 4900 100.
2. Uitgevoerd via PSP: Debet 2300 1150 → Credit 1100 1150.

### 3.8 Breakage na sluiting refund-periode
Debet 2100.W (rest) → Credit 4800. Alleen als de tenant dit toelaat en de juridische/fiscale behandeling bevestigd is (verschilt per land; sommige jurisdicties verplichten terugbetaling).

### 3.9 Platformfee
Per verkoop of bij settlement (volgens `fee_rules`): Debet 6300 Platformkosten → Credit 2500 Te betalen platformfees. Bij payout houdt de PSP (connect-model) de *application fee* in: Debet 2500 → Credit 1100.

## 4. Verwerking en consistentie

```mermaid
sequenceDiagram
    participant M as Bronmodule (POS/Payments/Wallet)
    participant L as LedgerService
    participant DB as MariaDB

    M->>L: post(JournalEntryDraft{source, postings})
    L->>L: valideer: balans, valuta, rekeningen van zelfde tenant, periode open
    L->>DB: BEGIN
    L->>DB: SELECT … FROM wallet_balances WHERE wallet_id IN (…) ORDER BY wallet_id FOR UPDATE
    L->>DB: SELECT hash FROM ledger chain head (tenant) FOR UPDATE
    L->>DB: INSERT journal_entries (prev_hash, hash)
    L->>DB: INSERT ledger_postings
    L->>DB: UPDATE wallet_balances (balance, version+1)
    L->>DB: INSERT outbox_messages (LedgerEntryPosted)
    L->>DB: COMMIT
```

- Locks altijd in vaste volgorde (op `wallet_id`) om deadlocks te vermijden.
- **Hash-chain-head per tenant is een serialisatiepunt.** Bij hoog volume wordt de keten per *(tenant, event)* of per *(tenant, shard)* gesplitst; ontwerpkeuze uitgewerkt in Sprint 1 met loadtest (doel: 200 boekingen/s per event).
- Unieke sleutel `(source_type, source_uuid)` garandeert dat dezelfde bron nooit twee keer geboekt wordt.
- Verboden: `float`, saldo-updates buiten `LedgerService`, boekingen zonder bron.

## 5. Controles en reconciliatie

| Controle | Frequentie | Actie bij afwijking |
|---|---|---|
| Σ debet = Σ credit per entry en globaal per tenant | Continu (in code) + elk uur (job) | Alert P1 |
| `wallet_balances` = Σ postings per wallet | Elk uur (steekproef), elke nacht (volledig) | Alert P1, projectie herberekenen na analyse |
| Hash-chain integriteit | Elke nacht + bij elke settlement | Alert P1, incidentprocedure |
| PSP-settlementrapport ↔ `1100` PSP-clearing | Dagelijks per PSP | `reconciliation_items` voor handmatige opvolging |
| Kas-telling ↔ `1200` bij shift-afsluiting | Per shift | Kasverschil boeken (rekening kasverschillen) + melding |
| Offline envelopes ↔ geboekte orders | Na eventdag | Conflictenlijst |
| Ketenanker extern opslaan (object storage met object lock / WORM) | Elk uur | — |

## 6. Geldstromen en regelgeving

**Aanbevolen model: PSP-platformmodel (Mollie Connect / Stripe Connect / Adyen for Platforms).**

```mermaid
flowchart LR
    V[Bezoeker] -->|betaalt opwaardering| PSP
    PSP -->|saldo op connected account| ORG[Merchant-account organisator]
    PSP -->|application fee| EOS[EventOS]
    ORG -->|refunds via PSP| V
```

- Het geld komt terecht op de **merchant-rekening van de organisator** bij de PSP; EventOS is technisch dienstverlener en ontvangt enkel zijn fee. EventOS houdt dus geen gelden van derden aan.
- Het tegoed is een **closed-loop** voorwaarde: alleen bruikbaar bij die organisator/dat event. Dit valt doorgaans onder de uitsluiting voor *beperkte netwerken* (PSD2 art. 3(k)) — **juridisch te bevestigen**, inclusief meldplicht bij de toezichthouder boven volumedrempels.
- **Btw**: opwaarderen is in de regel een *meervoudige-doeleindenvoucher* (MPV) → btw verschuldigd bij besteding, niet bij opwaardering (zoals in §3.2 geboekt). Per land te valideren met een fiscalist.
- **Fiscale kassa**: in sommige landen gelden eisen voor kassasystemen (BE: GKS/FDM in horeca; DE: TSE; FR: NF525). Het POS-ontwerp houdt hier rekening mee via de `receipts.fiscal_signature`-hook en de module `Integrations`.
- **Kaartdata**: EventOS raakt nooit kaartgegevens aan (hosted checkout / PSP-terminals) → minimale PCI DSS-scope (SAQ A).

## 7. Settlement van een event

1. Event-status `closed` → geen nieuwe verkopen; offline-sync blijft open tot alle toestellen gesynchroniseerd zijn (of deadline).
2. Conflicten afhandelen (overdrafts, gaten).
3. Refund-periode (bv. 14 dagen): bezoekers vragen restsaldo terug.
4. Na refund-periode: breakage (indien toegestaan) of verplichte terugbetaling.
5. `settlement` berekenen: bruto-omzet per verkooppunt/vendor, btw, PSP-kosten, platformfees, refunds, breakage → nettobedrag.
6. Periode afsluiten (`ledger_periods`), hash-anker, rapportage + boekhoudexport.
7. Payout via PSP; reconciliatie bevestigt ontvangst.
