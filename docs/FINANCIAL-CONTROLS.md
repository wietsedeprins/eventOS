# EventOS – Financiële controles

> Status: **Sprint 11.** Dit document vat samen welke controles op het geld bestaan, wie ze uitvoert en hoe een verschil wordt afgehandeld. Hoe het geld technisch geboekt wordt, staat in [FINANCIAL-ARCHITECTURE.md](FINANCIAL-ARCHITECTURE.md).

## 1. Principes

1. **Eén waarheid: het grootboek.** Elk bedrag gaat via `LedgerService`, het enige schrijfpad. Saldi zijn projecties die de reconciliatie elke dag tegen het grootboek controleert.
2. **Onveranderlijk.** Boekingen en de auditlog zijn append-only, afgedwongen met databasetriggers en niet alleen in code. Een fout corrigeer je met een tegenboeking, nooit door iets te wijzigen.
3. **Een hash-chain per organisatie.** Een gewijzigde of verwijderde boeking breekt de keten, en de reconciliatie ziet dat.
4. **Geen automatische correctie** ([ADR-0009](adr/0009-no-automatic-correction-of-financial-differences.md)). Een verschil wordt geregistreerd en blijft open tot een persoon het met een verplichte motivatie afsluit. Er wordt daarbij niets geboekt.
5. **Geen kaartgegevens.** Opwaarderen gebeurt op de betaalpagina van de provider. EventOS ziet en bewaart nooit een kaartnummer, vervaldatum of CVC. Een kaartopwaardering aan de kassa registreert alleen het kanaal `pos_card`. De betaalterminal is van de provider.

## 2. Betaalcontroles

| Controle | Hoe |
|---|---|
| Geld beweegt alleen na bevestiging door de provider | Een opwaardering wordt pas geboekt bij `succeeded`, via een ondertekende webhook of polling bij de provider |
| Valse webhooks | Handtekening (HMAC) en tijdstempel (maximaal 300 s, tegen replay). Is een van beide fout, dan volgt HTTP 400 en wordt de payload niet bewaard |
| Dubbele webhooks | Inbox met lock: een tweede levering is `duplicate` en er wordt niets geboekt |
| Bedrag, valuta of status klopt niet | `requires_review`: **niets geboekt**, zichtbaar in de reconciliatie (`payments_review`) |
| Dubbel klikken of opnieuw versturen | Verplichte `Idempotency-Key` op elk verzoek dat geld beweegt, plus unieke indexen |
| Overbesteding bij gelijktijdige verkopen | Row lock op de wallet, controle onder de lock, projectie die `InsufficientFunds` geeft, en een `CHECK` in de database (saldo ≥ 0). De concurrency-suite bewijst dit met echte parallelle processen |
| Prijs gewijzigd tijdens het afrekenen | `expected_total`: wijkt de prijs af, dan volgt 409 `price_changed` en wordt niets aangerekend |
| Geblokkeerde wallet | Weigert aankopen, opwaarderingen, reserveringen en terugbetalingen |
| Sandbox in productie | `eventos:launch:check` faalt, en de configuratie weigert de sandbox in productie |

## 3. Refundcontroles

| Controle | Hoe |
|---|---|
| Wie | Refund van een verkoop of van walletsaldo: recht `event.refunds.create` (eventmanager of beheerder). Een kassier kan alleen de eigen verkoop annuleren, binnen het annuleervenster (`event.sales.void`). De bezoeker vraagt zelf de terugbetaling van zijn tegoed aan. Elke actie wordt geauditeerd met actor en IP |
| Hoeveel | Nooit meer dan verkocht (`refunded_amount ≤ amount`, per bonregel). Een terugbetaling van tegoed gaat nooit verder dan de online betalingen die eronder liggen. Contant opgewaardeerd geld wordt niet online terugbetaald (`refund_exceeds_online_payments`) |
| Waarheen | Altijd naar de oorspronkelijke online betaling (nieuwste eerst), nooit naar een ander rekeningnummer |
| Exact | Een refund van een volledige verkoop is een exacte tegenboeking. Een gedeeltelijke refund boekt btw en statiegeld per regel |
| Mislukte uitbetaling | Tegenboeking: het geld staat weer op de wallet. `maintain` probeert onbeantwoorde refunds opnieuw met dezelfde idempotentiesleutel bij de provider |
| Openstaand | Rekening 2300 moet gelijk zijn aan de openstaande refunds (`refunds_payable`) |

## 4. Reconciliatie

`Reconciler` draait **dagelijks om 04:30** (`eventos:finance:maintain --reconcile`) en op aanvraag (`POST /organizations/{org}/finance/reconciliations`, recht `finance.view`). De controles per organisatie:

| # | Controle | Wat moet kloppen |
|---|---|---|
| 1 | `ledger_balanced` | Per boeking: debet = credit |
| 2 | `hash_chain` | De keten van boekingen is ongebroken |
| 3 | `wallet_projection` | `wallet_accounts` = grootboek = `wallet_ledger` (som en laatste lopend saldo); geen negatief saldo |
| 4 | `payment_bookings` | Elke geslaagde betaling precies één keer geboekt voor haar bedrag; geen boeking voor een niet-geslaagde |
| 5 | `payments_review` | Betalingen die de engine niet automatisch kon verwerken |
| 6 | `refunds_payable` | Saldo 2300 = openstaande terugbetalingen |
| 7 | `psp_clearing` | Saldo 1100 = geslaagde online betalingen − uitbetaalde refunds |
| 8 | `sales` | Elke verkoop: boeking = bedrag, bonregels = bedrag, refunds = `refunded_amount` |
| 9 | `offline_allocations` | Verbruik van elke offline allocatie = offline verkopen die erop geboekt zijn, en nooit meer dan toegekend |
| 10 | `webhooks` | Geen mislukte webhookleveringen |
| 11 | `offline_sync` | Geen records in quarantaine, geen open conflicten, geen ontbrekende `server_seq`-reeksen van Local Servers |

**Commando's**

| Commando | Gebruik |
|---|---|
| `eventos:finance:maintain [--reconcile]` | Onderhoud (elke 5 min) en de dagelijkse reconciliatie. Contacteert de provider, logt `critical` bij verschillen en zet de heartbeat |
| `eventos:finance:reconcile [--organization=uuid] [--json] [--fail-on-discrepancies]` | **Nieuw in Sprint 11.** Alleen reconciliatie: geen providercalls, geen meldingen, geen heartbeat. Geschikt voor de restore-test, controles na een incident en audits. Met `--fail-on-discrepancies` is de exitcode 1 bij een verschil |

Tests: `tests/Feature/Payments/ReconciliationTest.php`, `ReconcileCommandTest.php`, `RefundTest.php`, `tests/Feature/Edge/SyncReconciliationTest.php` (verschillenregister en offline sync) en de concurrency-suite.

## 5. Een verschil afhandelen (auditbaar proces)

```mermaid
flowchart LR
    R[Reconciliatie vindt verschil] --> O[Register: open<br/>+ critical log<br/>+ health warn]
    O --> A{Analyse door finance}
    A -->|verklaard, geen fout| E[resolve: explained<br/>notitie ≥ 10 tekens]
    A -->|fout in de boeken| C[Correctie als normale,<br/>geauditeerde handeling<br/>bv. tegenboeking via refund]
    C --> K[resolve: corrected<br/>+ correction_reference]
```

1. Een run registreert het verschil in `financial_discrepancies` (ontdubbeld, met teller en evenement).
2. **Finance analyseert.** Het Platform Admin (Financiën) en de API (`GET /organizations/{org}/finance/discrepancies`) tonen alle open verschillen.
3. Een eventuele correctie gebeurt **altijd als een gewone, geauditeerde bedrijfshandeling**: een refund, een annulering, een beslissing over een offline conflict. Nooit via SQL, en nooit door het systeem zelf.
4. Daarna sluit finance het verschil af (`POST …/discrepancies/{id}/resolve`):
   - `explained` of `corrected`;
   - een notitie van minstens 10 tekens;
   - bij `corrected` een verwijzing naar de correctie.

   Afsluiten boekt niets en wordt geauditeerd.
5. Verdwijnt een verschil vanzelf (een late webhook, een Local Server die alsnog synchroniseert), dan krijgt het `cleared_at`, maar het **blijft open** tot iemand het afsluit.

## 6. Offline reconciliatie

- Offline betalingen gebeuren alleen tegen een **vooraf gereserveerd en ondertekend budget** per wallet (D 2100 / C 2110). Een Local Server kan nooit meer uitgeven dan de cloud reserveerde.
- Elke offline transactie is ondertekend door het toestel. Ze zit in een hash-chain per toestel en draagt een `server_seq` van de Local Server. Ontbrekende reeksen ziet de reconciliatie (controle 11).
- Wat niet geboekt kan worden (ongeldige handtekening, dubbele uitgave, onbekende wallet), gaat naar **quarantaine of conflicten**. Een persoon beslist erover, met een notitie.
- `GET /edge/reconciliation` geeft de Local Server de stand volgens de cloud. Het commando `reconcile` van de Local Server vergelijkt die met de lokale stand.
- Na het afrekenen van een allocatie wordt alleen `amount − consumed` teruggezet.

Details: [OFFLINE-PROTOCOL.md](OFFLINE-PROTOCOL.md) §8–9.

## 7. Financiële rapportering

| Rapport | Endpoint | Recht |
|---|---|---|
| Financieel overzicht per evenement (saldi per rekening, opwaarderingen, verkopen, refunds) | `GET …/events/{event}/finance/report` | `event.finance.view` |
| Omzet per evenement: bruto, terugbetaald, netto, btw, statiegeld; per verkooppunt en terminal (online en offline); opwaarderingen per kanaal; open allocaties; verschillen | `GET …/events/{event}/finance/revenue` | `event.finance.view` |
| Omzet per evenement voor de organisatie | `GET /organizations/{org}/finance/revenue` | `finance.view` |
| Reconciliaties en verschillenregister | `GET /organizations/{org}/finance/reconciliations`, `…/discrepancies` | `finance.view` |
| Platformtotalen (alle klanten, alleen totalen) | `GET /admin/finance` | platformbeheerder |

Elke query filtert expliciet op organisatie (en evenement). De tests in `tests/Feature/Payments`, `tests/Feature/Edge/SyncReconciliationTest.php` en `tests/Feature/Security` bewijzen dat een organisator geen cijfers, verschillen of quarantainerecords van een andere organisatie ziet of afsluit (404).

**Grenzen.** EventOS bereidt de boekhouding voor, maar is geen boekhoudpakket. Een export naar het boekhoudpakket van de organisator (CSV of koppeling) staat op de roadmap. Tot dan neemt de organisator de omzetrapporten over in zijn boekhouding.

## 8. Rollen en scheiding van taken

| Taak | Rol |
|---|---|
| Verkopen, opwaarderen aan de kassa, eigen verkoop annuleren binnen het venster | Medewerker van het evenement (`event.sales.create`, `event.wallets.topup`, `event.sales.void`) |
| Refunds | Eventmanager van het evenement (`event.refunds.create`) |
| Omzet van een evenement bekijken | Eventmanager (`event.finance.view`) |
| Reconciliatie starten en verschillen afsluiten | Alleen de organisatiebeheerder (`finance.view`) |
| Platformtotalen, alle klanten | Platformbeheerder (achter een IP-allowlist) |

De standaardrollen scheiden zo refunds (eventmanager) van het afsluiten van verschillen (organisatiebeheerder). Aanbeveling voor go-live: geef de rol organisatiebeheerder alleen aan wie financieel eindverantwoordelijk is (zie de [beheerdershandleiding](manuals/ADMINISTRATOR.md) §3).
