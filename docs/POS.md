# Productcatalogus en POS (Sprint 5)

Volledige API-specificatie: [`docs/openapi/eventos-pos.yaml`](openapi/eventos-pos.yaml) (OpenAPI 3.1, gevalideerd).
Dit document beschrijft het model, de regels en de afwegingen.

## 1. Datamodel

Alle tabellen dragen `organization_id` en gebruiken samengestelde foreign keys `(organization_id, x_id)`: een product, prijs, terminal of verkoop kan in de database niet naar gegevens van een andere organisatie verwijzen.

| Tabel | Inhoud |
|---|---|
| `product_categories` | Categorieën per evenement (naam uniek, `sort_order`, `is_active`) |
| `products` | Product per evenement: naam, omschrijving, SKU, categorie, `vat_rate` (0/6/12/21), `deposit_amount` (statiegeld, zonder btw), `is_active` |
| `product_prices` | **Prijshistoriek.** Bedrag incl. btw, `valid_from`/`valid_until` (microseconden), optioneel `point_of_sale_id` (uitzondering voor één verkooppunt). Een prijs wordt nooit gewijzigd: een nieuwe prijs sluit de vorige af op exact hetzelfde moment. |
| `points_of_sale` | Bar, foodstand, kassa, merchandise, andere (`type`), locatie, `is_active` |
| `point_of_sale_products` | Welke producten een verkooppunt verkoopt, met volgorde op de kassa |
| `terminals` | Toestellen van een verkooppunt (meerdere per verkooppunt), `status` active/disabled, `last_sale_number` (bonnummering) |
| `terminal_assignments` | Medewerker ↔ verkooppunt (alle terminals) of één terminal; `revoked_at` bewaart ingetrokken toewijzingen |
| `sales` | Verkoop: organisatie, evenement, verkooppunt, **terminal (NOT NULL)**, bonnummer per terminal, wallet, kassier, bedragen, status, `idempotency_key` + `request_hash`, **`journal_entry_id` (NOT NULL)** |
| `sale_items` | Bonregels met **snapshot**: omschrijving, eenheidsprijs, btw-tarief, statiegeld, `product_price_id` (de exacte prijsperiode), `refunded_quantity` |

`refunds` kreeg `sale_id` en `items` (welke regels, hoeveel). De Sprint 4-tabel `purchases` is vervangen: bestaande aankopen worden bij de migratie omgezet naar `sales` op een inactief verkooppunt "Migratie (Sprint 4)" met een uitgeschakelde terminal per evenement, en refunds verwijzen voortaan naar de verkoop.

**Elke verkoop is gekoppeld aan een evenement, organisatie, terminal en financiële transactie** – afgedwongen met NOT NULL-kolommen en foreign keys, en nagekeken door de reconciliatie (check 8).

## 2. Rechten

| Recht | Eventmanager | Medewerker |
|---|---|---|
| `event.catalog.view` – catalogus lezen | ✓ | ✓ |
| `event.catalog.manage` – categorieën, producten, prijzen, (de)activeren | ✓ | |
| `event.pos.manage` – verkooppunten, terminals, toewijzingen; elke terminal gebruiken | ✓ | |
| `event.sales.create` – verkopen, **enkel op een toegewezen terminal** | ✓ | ✓ |
| `event.sales.void` – eigen verkoop annuleren binnen het annuleervenster | ✓ | ✓ |
| `event.sales.view` – verkoophistoriek van het hele evenement | ✓ | |
| `event.refunds.create` – refunds per regel of volledig, annuleren zonder venster | ✓ | |

Beperkte gebruikersrechten voor kassamedewerkers: een evenementrol alleen volstaat niet om te verkopen; er is altijd een toewijzing nodig. Een medewerker ziet via `GET pos/terminals` enkel de eigen terminals, nooit de POS-configuratie, de historiek van het hele evenement of de financiële rapporten. Toewijzen kan enkel aan leden van de organisatie die via hun evenementrol `event.sales.create` hebben.

## 3. Verkoopflow

```
GET  pos/terminals                         → mijn terminals
GET  pos/terminals/{t}/catalog             → productgrid met prijs van dit verkooppunt
POST pos/terminals/{t}/cart                → winkelmandje berekenen (niets aangerekend)
POST pos/terminals/{t}/sales  🔁           → afrekenen met wallet (uuid of QR) → bon
GET  pos/terminals/{t}/sales               → historiek van de terminal (+ totalen)
POST sales/{s}/void           🔁           → kassier annuleert (binnen het venster)
POST sales/{s}/refunds        🔁           → refund van regels of alles wat overblijft
```

- **Prijzen komen altijd van de server.** De client stuurt enkel `product` + `quantity`. Prijs = uitzondering van het verkooppunt, anders de standaardprijs. Product moet actief zijn, in een actieve categorie (of geen) en gekoppeld aan het verkooppunt.
- **Prijswijzigingen.** Met `expected_total` stuurt de terminal het totaal dat de klant zag. Wijkt dat af van de serverprijs → `409 price_changed` met de nieuwe regels; er wordt niets aangerekend. Een verkoop neemt een gedeelde lock op de productrijen; `SetProductPrice` een exclusieve. Een verkoop ziet dus de oude óf de nieuwe prijs, en de bon verwijst naar de exacte prijsperiode (`product_price_id`). Latere prijs- of productwijzigingen veranderen een bon nooit.
- **Gelijktijdige verkopen.** Eén transactie, lockvolgorde wallet → terminal → producten → prijzen (dezelfde volgorde als top-ups en refunds: wallet eerst). De wallet-lock serialiseert alle uitgaven op één wallet: nooit meer uitgeven dan het saldo. De terminal-lock geeft bonnummers zonder gaten. Deadlocks worden tot 3 keer opnieuw geprobeerd.
- **Dubbele betaalverzoeken.** `Idempotency-Key` is uniek per organisatie; samen met de `request_hash` (wallet + terminal + winkelmandje). Herhaling → oorspronkelijke bon (`200`, `Idempotent-Replayed: true`), ook na een prijswijziging. Zelfde sleutel, ander verzoek (andere terminal, wallet of mandje) → `422 idempotency_key_reused`.
- **Boeking.** D 2100 (wallet) / C 4000 (netto omzet) + C 2400 (btw) + C 2200 (statiegeld), journaalpost `sale` met bron `('sale', uuid)` en actor = kassier.

## 4. Annulering en refund

| | Wie | Wat | Boeking |
|---|---|---|---|
| **Annuleren** (`void`) | Kassier met `event.sales.void`: eigen verkoop, nog toegewezen, binnen `EVENTOS_POS_VOID_WINDOW_MINUTES` (10). Met `event.refunds.create`: altijd. | Volledige, nog niet terugbetaalde verkoop → status `cancelled` | Tegenboeking van de verkoop (`reversal`) |
| **Refund** | `event.refunds.create` | Regels (`[{line, quantity}]`) of alles wat overblijft → `partially_refunded` / `refunded` | Eerste volledige refund: tegenboeking; anders D 4000 / D 2400 / D 2200, C 2100 |

Btw bij een refund per regel: `btw(reeds terug + aantal) − btw(reeds terug)`, waarbij de volledige regel altijd de btw neemt die op de regel staat. Een regel die in stappen wordt terugbetaald, verliest of wint dus nooit een cent. Refunds zijn toegestaan op een geblokkeerde wallet (het tegoed blijft daar bevroren).

## 5. Rapportering en reconciliatie

`GET finance/report` bevat per evenement: aantal verkopen, geannuleerde verkopen, bruto, btw per tarief (uit de bonregels), statiegeld, terugbetaald, **omzet per verkooppunt** en de **top 10 producten** (netto aantal).

Reconciliatie check 8 (`sales`): per verkoop is de boeking op 2100 gelijk aan het bedrag, tellen de bonregels op tot het bedrag, en tellen de refunds op tot `refunded_amount` (≤ bedrag).

## 5b. Kassa-app (Sprint 7)

De native kassa ([`apps/pos-app`](../apps/pos-app/README.md), Flutter, iOS en Android) verkoopt altijd via de EventOS Local Server ([OFFLINE-PROTOCOL.md](OFFLINE-PROTOCOL.md)), ook als het internet wegvalt. De cloud-endpoints hierboven blijven bestaan voor beheer, rapportering en de webkassa.

- **Kassier**: medewerker meldt zich aan met een kassa-PIN (`PUT /me/pos-pin`). Wie welke terminal mag bedienen volgt dezelfde rechten als §2 (toewijzing aan verkooppunt of terminal, of eventbreed recht). De Local Server krijgt die lijst in de getekende configuratie.
- **Bon en attributie**: een offline verkoop krijgt bij de synchronisatie de kassier als `user_id`. Mag die de terminal (niet meer) gebruiken, dan wordt de verkoop toch geboekt maar gemarkeerd (`staff_not_allowed` / `staff_missing`) voor controle.
- **Prijzen**: het productraster komt uit de getekende catalogus van de terminal (met categorieën); de Local Server rekent elk totaal na.

## 6. Tests

| Bestand | Wat |
|---|---|
| `tests/Feature/Pos/CatalogTest.php` | Categorieën, producten, btw-validatie, prijshistoriek, prijsuitzondering per verkooppunt, (de)activeren, verborgen/ontkoppelde producten, staff mag lezen maar niet wijzigen |
| `tests/Feature/Pos/SaleFlowTest.php` | Winkelmandje, afrekenen, bon en koppeling aan transactie; prijswijziging vóór betaling (`price_changed`, snapshot); dubbele betaalverzoeken; terminaltoewijzing en beperkte rechten; annuleren en refunds volgens rechten; historiek |
| `tests/Feature/Pos/PosTenantIsolationTest.php` | Elk catalogus-, POS- en verkoopendpoint met identifiers van een andere organisatie (via hun én onze URL-ruimte) en van een ander evenement → 404, niets gewijzigd |
| `tests/Feature/Edge/StaffSignInTest.php` | Kassa-PIN instellen (wachtwoord, zwakke PIN's), medewerkers per terminal in de getekende configuratie (rechten, geen PIN, andere organisatie), categorieën, kassier-attributie en vlaggen bij offline verkopen |
| `apps/pos-app/integration_test` | Kassa-app tegen de echte backend en Local Server: QR-scanning, verkoop, offline transacties, vergrendeling, herstel na crash |
| `tests/Concurrency/ConcurrentPaymentsTest.php` | Echte parallelle processen: 10 verkopen op 2 terminals (bonnummers zonder gaten, saldo exact 0), prijswijziging midden in een rush (nooit een onbevestigde prijs aangerekend), dezelfde sleutel vanaf twee terminals tegelijk (één betaling), plus de Sprint 4-scenario's |
