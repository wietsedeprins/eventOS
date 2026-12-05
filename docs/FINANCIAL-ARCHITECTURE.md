# EventOS – Financiële architectuur

> Status: **Kern geïmplementeerd in Sprint 4** (zie §8 voor wat gebouwd is en waar het afwijkt van dit ontwerp) · Eigenaar: module `Ledger` (M8) met `Wallet`, `Payments`, `Settlement`

## 1. Principes

1. **Dubbel boekhouden.** Elke financiële gebeurtenis is een `journal_entry` met ≥ 2 `ledger_postings`; Σ debet = Σ credit.
2. **Immutable.** Boekingen worden nooit gewijzigd of verwijderd. Correcties zijn nieuwe boekingen (tegenboeking `reverses_entry_id` + nieuwe juiste boeking).
3. **Eén schrijfpad.** Alleen de `Ledger`-module schrijft postings, via `LedgerService::post(JournalEntryDraft)`. Andere modules leveren een draft aan; saldo's worden nergens anders gemuteerd.
4. **Saldo = projectie.** `wallet_accounts` (saldo per subrekening van een wallet) en het append-only `wallet_ledger` worden in dezelfde DB-transactie bijgewerkt en kunnen op elk moment uit het ledger herberekend worden.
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
    L->>DB: SELECT … FROM wallet_accounts WHERE wallet_id … FOR UPDATE
    L->>DB: SELECT hash FROM ledger chain head (tenant) FOR UPDATE
    L->>DB: INSERT journal_entries (prev_hash, hash)
    L->>DB: INSERT ledger_postings
    L->>DB: UPDATE wallet_accounts (balance, version+1) + INSERT wallet_ledger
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
| `wallet_accounts` = Σ postings = `wallet_ledger` per wallet | Elk uur (steekproef), elke nacht (volledig) | Alert P1, projectie herberekenen na analyse |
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

## 8. Implementatie (Sprint 4)

### 8.1 Tabellen

| Tabel | Rol | Schrijfregels |
|---|---|---|
| `journal_entries`, `ledger_postings` | Het grootboek (bron van waarheid) | Append-only (triggers weigeren UPDATE/DELETE); `reverses_entry_id` (uniek) voor tegenboekingen; `actor_type`/`actor_uuid` per boeking, mee in de hash |
| `wallets` | Wallet per bezoeker per event, status `active`/`blocked`/`closed` | Status via `ChangeWalletStatus` (rijlock, audit) |
| `wallet_accounts` | Subrekeningen `available` (2100.W) en `offline_reserved` (2110.W) met saldo en versie | Alleen `LedgerService`, onder rijlock; `CHECK (balance >= 0)` |
| `wallet_ledger` | Subgrootboek: één regel per wallet-posting met bedrag (+/−) en lopend saldo | Append-only (triggers) |
| `topups` | Opwaarderingen (online, `pos_cash`, `pos_card`) | Idempotent op `(wallet_id, idempotency_key)` |
| `payment_intents` | Eén betaalpoging bij de provider per online opwaardering | Status-machine (§8.3); nooit kaartdata, hoogstens merk + laatste 4 cijfers |
| `payment_webhooks` | Inbox van providermeldingen | Uniek op `(provider, provider_event_id)`; payload gesaneerd; ongeldige handtekening → `rejected` zonder payload |
| `sales`, `sale_items` | Verkopen met wallet aan een terminal (Sprint 5, vervangt `purchases`): bon met snapshot van prijs/btw/statiegeld, verplicht gekoppeld aan terminal en journaalpost – zie [POS.md](POS.md) | Idempotent op `(organization_id, idempotency_key)` + `request_hash` |
| `refunds` | `sale` (verkoop geannuleerd of per regel teruggestort op wallet, `items`) of `payout` (tegoed terugbetaald via provider) | Idempotent; `journal_entry_id` + `settlement_journal_entry_id` |
| `wallet_reservations` | Offline budgetten (§8.6) | Via `ManageReservations` |
| `financial_reconciliations` | Resultaat van elke reconciliatierun | Read-only controles, resultaat wordt bewaard |

`wallet_balances` (Sprint 3) is vervangen door `wallet_accounts`; de migratie bouwt saldi en subgrootboek opnieuw op uit de postings.

### 8.2 Regels in code

- **Integer eurocenten** overal (`BIGINT`), btw per lijn met *half-to-even* (`SaleCalculator::roundHalfEven`).
- **Eén schrijfpad**: elk bedrag gaat via `LedgerService::post()` of `LedgerService::reverse()`; geen enkele code wijzigt een saldo rechtstreeks.
- **Idempotentie** op drie niveaus: de `Idempotency-Key`-header van de client (verplicht voor elk verzoek dat geld beweegt), unieke indexen op de bedrijfstabellen, en `(source_type, source_uuid)` in het grootboek.
- **Locking** (altijd in deze volgorde, dus geen cycli): wallet-rij → (payment intent / terminal en verkoop / reservering) → ketenkop van de tenant → `wallet_accounts`. Webhooks locken eerst de inbox-rij, dan de intent. Transacties op het hoogste niveau worden bij een deadlock tot 3 keer herhaald.
- **Onvoldoende saldo** wordt drie keer bewaakt: controle onder de wallet-lock, controle in de projectie (`InsufficientFunds`, 409), en de database-`CHECK`.
- **Geen externe calls binnen een geldtransactie**, behalve de registratie van een betaling bij de provider onder de lock van de eigen intent (met de intent-uuid als idempotentiesleutel bij de provider).

### 8.3 Payment engine

`PaymentProvider`-interface (`createPayment`, `getPayment`, `parseWebhook` met handtekeningverificatie, `refund`), gekozen via `config/eventos.php` (`payments.default`). De **sandbox-provider** beweegt geen echt geld, heeft een eigen betaalpagina (`/sandbox/checkout/{ref}`, zonder kaartvelden), ondertekent webhooks met HMAC-SHA256 (`Sandbox-Signature: t=…,v1=…`, 300 s tolerantie tegen replay) en weigert refunds van een bedrag dat op 13 cent eindigt (om mislukte refunds te testen). In productie wordt de sandbox geweigerd.

Status van een intent: `created → pending → succeeded | failed | cancelled | expired`. Een eindstatus verandert nooit meer.

| Situatie | Gevolg |
|---|---|
| `succeeded` (webhook of polling) | D 1100 / C 2100.W, bron `payment_intent` |
| Dezelfde webhook opnieuw of gelijktijdig | Inbox-lock → `duplicate`, niets geboekt |
| Zelfde status onder een nieuw event-id | `payment_unchanged`, niets geboekt |
| Geld ontvangen na `failed`/`cancelled`/`expired`, of ander bedrag/valuta | `requires_review`, **niets geboekt**, zichtbaar in reconciliatie |
| Ongeldige of verlopen handtekening | HTTP 400, `rejected`, payload niet bewaard |
| Provider onbereikbaar bij starten | HTTP 503, intent blijft `created`; opnieuw proberen met dezelfde sleutel registreert dezelfde intent |

### 8.4 Boekingen

| Gebeurtenis | Boeking | Bron |
|---|---|---|
| Online opwaardering | D 1100 / C 2100.W | `payment_intent` |
| Kassa-opwaardering cash / kaart | D 1200 of D 1110 / C 2100.W | `topup` |
| Verkoop aan een terminal | D 2100.W / C 4000 + C 2400 + C 2200 | `sale` |
| Annulering of eerste volledige refund van een verkoop | Exacte tegenboeking (`reverses_entry_id`) | `refund` |
| Refund van bonregels | D 4000/2400/2200 exact per regel (btw per eenheid, laatste eenheid neemt de rest) / C 2100.W | `refund` |
| Terugbetaling aangevraagd | D 2100.W / C 2300 per onderliggende online betaling (nieuwste eerst) | `refund` |
| Terugbetaling uitgevoerd | D 2300 / C 1100 | `refund_settlement` |
| Terugbetaling mislukt | Tegenboeking van de aanvraag (geld terug op de wallet) | `refund_settlement` |
| Offline budget reserveren / vrijgeven | D 2100.W / C 2110.W en omgekeerd | `wallet_reservation(_release)` |

Afwijkingen van §3 (bewust uitgesteld): geen PSP-kosten (6100) en refund-kosten (4900) — de sandbox rekent geen kosten aan; geen overdraft (1300), want online betalen kan niet onder nul. Contant opgewaardeerd tegoed wordt niet online terugbetaald (`refund_exceeds_online_payments`).

### 8.5 Walletblokkering

Een geblokkeerde wallet weigert aankopen, nieuwe opwaarderingen, reserveringen en terugbetalingen (409 `wallet_not_active`). Er wordt niets geboekt bij blokkeren; het saldo blijft staan. Een betaling die de bezoeker al deed, wordt nog bijgeschreven (het is zijn geld), en een correctie van een eerdere aankoop door een medewerker kan nog.

### 8.6 Offline budgetten en offline verkopen

Zie `docs/OFFLINE-PROTOCOL.md` §5 en §8–9. Allocaties voor een Local Server: D 2100.W / C 2110.W bij toekennen; een offline verkoop boekt D 2110.W / C 4000 + 2400 + 2200 (bron `offline_transaction`, kanaal `offline`); afrekenen geeft enkel `amount − consumed` terug (D 2110.W / C 2100.W). De reconciliatie controleert 2110 tegen de open allocaties (check `offline_allocations`).

### 8.7 Reconciliatie

`Reconciler` (endpoint `POST /organizations/{org}/finance/reconciliations`, dagelijks via `eventos:finance:maintain --reconcile`) controleert: balans per boeking, hash-keten, `wallet_accounts` = postings = `wallet_ledger`, elke geslaagde betaling exact één keer geboekt (en mislukte nooit), intents die nazicht vragen, 2300 = openstaande refunds, 1100 = online ontvangen − uitbetaald, aankopen vs. boekingen, mislukte webhooks. Afwijkingen worden gemeld, nooit automatisch "rechtgezet".

`eventos:finance:maintain` (elke 5 minuten) sluit verlopen betalingen af na controle bij de provider, probeert onbeantwoorde refunds opnieuw en geeft verlopen reserveringen vrij.

### 8.8 Synchronisatie en reconciliatie (Sprint 8)

- **Check 11 `offline_sync`**: wat een Local Server autoriseerde en de cloud niet boekte. Dat zijn open records in quarantaine (verwacht = geclaimd bedrag, werkelijk = 0), open conflicten en ontbrekende `server_seq`-reeksen.
- **Register van reconciliatieverschillen** (`financial_discrepancies`, [ADR-0009](adr/0009-no-automatic-correction-of-financial-differences.md)):
  - Elke run registreert haar verschillen, ontdubbeld (`occurrences`), met het evenement waar de referentie naar wijst.
  - Wat een latere run niet meer vindt, krijgt `cleared_at`, maar blijft open.
  - Afsluiten gaat via `POST /organizations/{org}/finance/discrepancies/{id}/resolve`, met `resolution` = `explained` of `corrected`. Een notitie van minstens 10 tekens is verplicht. Bij `corrected` hoort een `correction_reference`. Het recht is `finance.view`, de actie wordt geauditeerd en er wordt **niets geboekt**.
- **Omzetrapport**:
  - `GET …/events/{event}/finance/revenue` (recht `event.finance.view`) geeft:
    - de omzet: bruto, terugbetaald, netto, btw, statiegeld en de netto-omzet excl. btw uit 4000;
    - de omzet per verkooppunt en per terminal, telkens online en offline;
    - de online en offline verkopen;
    - de opwaarderingen per kanaal;
    - de refunds;
    - de openstaande offline allocaties, met het saldo van 2110;
    - de reconciliatieverschillen, inclusief de offline sync-stand.
  - `GET /organizations/{org}/finance/revenue` geeft de omzet per evenement.
  - Elke query filtert expliciet op organisatie én evenement.

### 8.9 Tests

`tests/Feature/Edge/SyncReconciliationTest` (Sprint 8: gedeeltelijke synchronisatie, herhaalde synchronisatie, verkeerde handtekening, dubbele transactie, ontbrekende allocatie, herstart van cloud en Local Server, financiële reconciliatie, tenantgrenzen), `tests/Feature/Payments/*` (dubbele webhook, dubbele betaalopdracht, onvoldoende saldo, mislukte opwaardering, refunds, walletblokkering, reserveringen, kaartdata, tenantgrenzen, reconciliatie) en `tests/Concurrency/ConcurrentPaymentsTest` — echte parallelle PHP-processen tegen een aparte database (`eventos_concurrency`): 8 gelijktijdige aankopen op een te klein saldo, 6× dezelfde aankoop, 6× dezelfde webhook, 6× hetzelfde betaalverzoek en gemengde aankopen + opwaardering.
