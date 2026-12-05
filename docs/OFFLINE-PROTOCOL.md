# EventOS – Offline betalingsprotocol

> Status: **Geïmplementeerd in Sprint 6** · Protocolversie `2` · Beslissing: [ADR-0007](adr/0007-offline-payments-only-against-reserved-allocations.md)
>
> Code: cloud `apps/backend/src/Modules/Edge`, Local Server `apps/local-server`, gedeelde clientcode `packages/dart-offline`. Testvectoren: `docs/test-vectors/offline-v2.json`. Simulaties: `apps/local-server/tool/simulate.dart`.
>
> Versie 1 (Sprint 0) is vervangen. Die liet een toestel zonder verbinding zelf betalingen autoriseren ("modus C") en boekte tekorten achteraf als schuld. Versie 2 schrapt dat bewust: **er bestaat geen offline fallback die geld uitgeeft zonder vooraf gereserveerd budget.**

## 1. Uitgangspunten

1. **Geen onbeperkte offline betalingen.** Een walletbetaling zonder cloud wordt alleen goedgekeurd tegen een *allocatie*. Dat is een budget dat de cloud vooraf in het grootboek heeft gereserveerd (D 2100.W / C 2110.W) en ondertekend aan precies één Local Server heeft toegekend.
2. **Eén autoriteit per budget.** Alleen de Local Server die de allocatie bezit, mag ze uitgeven. POS-toestellen autoriseren nooit zelf. Een POS zonder verbinding met de Local Server toont **NIET betaald**.
3. **Geen dubbel gebruik.** De Local Server autoriseert in één SQLite-transactie (`BEGIN IMMEDIATE`). Twee terminals die tegelijk hetzelfde budget aanspreken, worden geserialiseerd: de tweede ziet het verbruik van de eerste.
4. **Alles is uniek, idempotent en ondertekend.** Elke betaling heeft een door de POS gegenereerde `tx` (UUIDv7). Twee handtekeningen verankeren ze in twee hash-chains: de POS tekent het verzoek, de Local Server de autorisatie. Lokaal en centraal geldt idempotentie op `tx`.
5. **Het cloud-ledger is de enige financiële waarheid.** De Local Server beslist binnen zijn budget. De cloud boekt en reconcilieert. Een allocatie wordt pas vrijgegeven als de cloud elke betaling erop kent.
6. **Begrensd risico.** Het maximale verlies bij een gecompromitteerde of verloren Local Server is de som van de openstaande allocaties. Die wordt begrensd door limieten per wallet, terminal, transactie en tijd (§7).

## 2. Componenten en netwerk

```mermaid
flowchart LR
  subgraph Site["Evenementterrein (LAN / Wi-Fi, privé-adressen)"]
    POS1[POS 1] -- HTTPS + mTLS --> LS[(Local Server<br/>SQLite)]
    POS2[POS 2] -- HTTPS + mTLS --> LS
  end
  LS -- "HTTPS, bearer token<br/>(uitgaand, kan wegvallen)" --> Cloud[(EventOS Cloud<br/>MariaDB, ledger)]
  Visitor[Visitor App<br/>QR EOS1] -. toont QR .-> POS1
```

| Eis | Invulling |
|---|---|
| Lokaal LAN/Wi-Fi | De Local Server luistert alleen op loopback of privé-adressen (RFC 1918, link-local, ULA). `serve` weigert een publiek bind-adres en elke verbinding van een publiek adres. |
| HTTPS | TLS 1.2+ met een servercertificaat van de **site-CA** van het evenement (P-256). De SAN bevat alleen de opgegeven LAN-hostnamen of privé-IP's. |
| Device certificates | Elke POS heeft een clientcertificaat (P-256, `clientAuth`) van dezelfde site-CA. De Local Server eist mTLS en controleert de **vingerafdruk** (sha256 over DER) tegen de getekende configuratie. Een ingetrokken toestel valt af bij de volgende configuratie. |
| Veilige serveridentiteit | De POS vertrouwt alleen de site-CA die hij bij enrollment kreeg, niet de publieke roots. Configuratie en allocaties zijn met Ed25519 door het platform ondertekend. De publieke sleutel wordt bij enrollment vastgepind. |
| Geen publieke toegang | Er is geen inkomende verbinding vanuit internet nodig: de Local Server praat zelf uitgaand met de cloud. |

## 3. Registratie (enrollment)

1. **Local Server**: de organisator maakt een server aan (`POST /organizations/{org}/events/{event}/edge/servers`) en krijgt een eenmalige code `XXXX-XXXX-XXXX-XXXX`. Die is 15 minuten geldig; alleen de sha256 ervan wordt bewaard.
2. `local_server enroll --cloud … --code … --hostname 10.0.0.2` maakt lokaal een P-256-sleutel en een CSR, en roept `POST /edge/enroll` aan. De cloud geeft terug:
   - het servercertificaat (30 dagen), de site-CA en de publieke platformsleutel (Ed25519);
   - een bearer token `eosls_…`, waarvan alleen de hash in de cloud staat.
3. **POS**: de organisator registreert een toestel op een terminal en krijgt een code. Het toestel maakt een P-256-sleutel en stuurt code + CSR naar `POST /v1/enroll` op de Local Server. Die geeft ze door aan `POST /edge/devices/enroll`. De POS krijgt een clientcertificaat terug en vanaf dan praat hij alleen nog met mTLS.
4. Intrekken (`…/servers/{id}/revoke`, `…/devices/{id}/revoke`):
   - een server: het token werkt niet meer;
   - een toestel: het verdwijnt uit de getekende configuratie. Records die het toestel later nog tekent, worden in de cloud conflicten.

Enrollment vereist de cloud. Een nieuw toestel kan dus niet tijdens een internetstoring worden toegevoegd.

## 4. Configuratie en catalogus

`GET /edge/config` geeft een Ed25519-getekend document met:
- het evenement en de serveridentiteit;
- het beleid (§7);
- de verkooppunten met hun terminals en de catalogus tegen de **effectieve prijs** (verkooppuntprijs, anders standaardprijs; prijs-uuid, bedrag, btw, statiegeld);
- de geregistreerde toestellen (uuid, terminal, vingerafdruk);
- de productcategorieën (uuid, naam) en per catalogusregel de categorie (Sprint 7, voor het productraster);
- per terminal de medewerkers die er mogen verkopen (`staff: [{user, name, pin_hash}]`): actieve leden van de organisatie met een kassa-PIN die volgens de POS-rechten (verkooppunt of terminal, of eventbreed) toegang hebben. `pin_hash` is bcrypt; de hashes verlaten de Local Server nooit (§6.6).

De versie is een hash van de inhoud. De Local Server verifieert de handtekening en past het document atomair toe. De POS haalt de catalogus van zijn terminal op via `GET /v1/catalog`.

## 5. Allocaties (offline budgetten)

| Stap | Cloud | Grootboek |
|---|---|---|
| Toekennen `POST /edge/allocations` (idempotency key) | Voor elke actieve wallet met een actief QR-medium en `available > 0`: `amount = min(available, wallet_allocation_amount − al gehouden)`. Status `active`, `local_server_id` gezet, `expires_at = nu + allocation_ttl_minutes`. | D 2100.W / C 2110.W |
| Toekenning | Elke allocatie is een Ed25519-getekend document: `{allocation, wallet, amount, currency, expires_at, media:[{uuid, secret}]}`. De Local Server verifieert ze en bewaart ze. | — |
| Aanvullen | Na gesynchroniseerd verbruik vult een volgende ronde aan tot de cap. | D 2100.W / C 2110.W |
| Terugroepen | De organisator roept de offline bestedingen van een wallet terug, bv. vóór een terugbetaling. Een geblokkeerde wallet krijgt hetzelfde signaal. De Local Server bevriest de allocatie en rekent af. Na een terugroeping krijgt de wallet `recall_cooldown_hours` (24 u) geen nieuwe allocatie. | — |
| Afrekenen `POST /edge/allocations/{id}/release` | De Local Server meldt `consumed_amount` en `transaction_count`. De cloud geeft alleen vrij als **alle** offline transacties van die allocatie bekend zijn, beide cijfers kloppen en er geen open conflict is. Daarna geeft ze `amount − consumed` terug; status `settled`. | D 2110.W / C 2100.W (rest) |
| Verlopen | De Local Server autoriseert niet meer na `expires_at`. Onderhoud (`eventos:finance:maintain`) geeft een niet-afgerekende allocatie pas vrij na `expires_at + settle_grace_hours` (72 u). Een server die terugkomt, kan dus nog synchroniseren. | D 2110.W / C 2100.W |

Een allocatie van een Local Server kan **niet** door de bezoeker of via de gewone reserverings-API worden vrijgegeven (409 `held_by_local_server`). Gereserveerd tegoed kan online niet worden uitgegeven of terugbetaald. Daarom kan hetzelfde geld nooit tegelijk online en offline worden besteed.

## 6. Autorisatie van een betaling

### 6.1 Verzoek van de POS

```json
{"v":2,"type":"payment","tx":"<uuidv7>","event":"<uuid>","device":"<uuid>","terminal":"<uuid>",
 "seq":7,"prev":"<sha256 van het vorige toestelrecord>","at":"2026-12-05T07:14:28.009Z",
 "qr":"EOS1:<medium>:<stap>:<code>",
 "lines":[{"product":"<uuid>","price":"<uuid>","qty":2,"unit":300,"vat":"21","deposit":50}],
 "amount":700,"currency":"EUR","staff":"<uuid van de aangemelde kassier>"}
```

- `POST /v1/payments` met `{payload, signature}`. `payload` is de **exacte JSON-string**. De handtekening is ES256 (DER, base64url zonder padding) over precies die bytes. Er is geen canonicalisatie nodig: de bytes worden nooit opnieuw opgebouwd.
- `seq`/`prev` vormen de hash-chain van het toestel. Genesis is 64 nullen. Tijden hebben de vorm `Y-m-d\TH:i:s.v\Z` (UTC).
- De POS slaat het verzoek **eerst in zijn outbox** op (SQLite) en verstuurt het pas daarna.
- `staff` (Sprint 7) is de medewerker die op dit toestel aangemeld is (§6.6). Het veld valt onder de handtekening.

### 6.2 Controles op de Local Server (in deze volgorde, alles binnen `BEGIN IMMEDIATE`)

1. Handtekening tegen de sleutel uit het mTLS-certificaat. Het toestel moet in de configuratie staan en mag niet ingetrokken zijn.
2. **Idempotentie op `tx`**:
   - hetzelfde verzoek (zelfde request-hash) geeft dezelfde ondertekende autorisatie terug (`replay`);
   - een andere inhoud met dezelfde `tx` wordt geweigerd: `tx_reused`.
2b. Kassier: voor dit toestel moet een actieve sessie bestaan van precies de `staff` uit het verzoek, en die medewerker moet in de configuratie bij deze terminal staan. Anders 401 `staff_not_signed_in` of 403 `staff_not_allowed`.
3. Toestelketen: `seq` = laatste + 1 en `prev` = laatste hash. Anders volgt 409 `sequence_mismatch` met `expected`. Het tijdstip moet binnen `clock_skew_seconds` liggen.
4. Tijdslimiet: als het laatste cloudcontact langer dan `max_offline_minutes` geleden is, volgt `offline_too_long`.
5. Prijzen: elke regel moet bestaan in de getekende catalogus van die terminal. Het totaal wordt herberekend (btw half-to-even, statiegeld zonder btw) en moet gelijk zijn aan `amount`.
6. `amount ≤ max_transaction_amount`.
7. QR `EOS1`: het medium moet in een allocatie staan. De code is een TOTP-achtige HMAC met het mediumgeheim, tijdstap ±1 (§6.3).
8. Per wallet: niet-gesynchroniseerd + `amount ≤ max_wallet_unsynced_amount`. Per terminal: niet-gesynchroniseerd + `amount ≤ max_terminal_unsynced_amount`.
9. Eén actieve, niet-verlopen en niet-bevroren allocatie van die wallet moet het **volledige** bedrag dekken. Anders volgt `no_offline_budget` of `insufficient_offline_budget`.
10. Verbruik ophogen, autorisatie toevoegen aan de serverketen, tekenen, auditregel schrijven en committen.

Elke weigering wordt in de audit log geschreven. Een weigering laat de toestelketen **niet** opschuiven.

### 6.3 QR-geheimen

De Local Server krijgt bij elke allocatie de geheimen van de actieve QR-media van die wallet. Daarmee kan hij een QR offline controleren. Dat is dezelfde verificatie die de cloud online uitvoert (Sprint 3, `EOS1`). Gevolg: wie de schijf van de Local Server bemachtigt, kan QR-codes namaken voor wallets met een allocatie. Maar hij kan nooit meer uitgeven dan de openstaande allocaties, en alleen via een geregistreerd toestel. Zie §11.

### 6.4 Autorisatie van de Local Server

```json
{"v":2,"type":"authorization","tx":"<uuid>","event":"<uuid>","server":"<uuid>","seq":42,
 "prev":"<sha256 vorige serverrecord>","request":"<sha256 van de toestelpayload>",
 "allocation":"<uuid>","wallet":"<uuid>","amount":700,"remaining":8050,"at":"…"}
```

Tekening: ES256 met de serversleutel, waarvan het certificaat van de site-CA komt. De POS beschouwt een betaling **alleen als goedgekeurd** als drie voorwaarden gelden:
- de serverhandtekening klopt voor het vastgepinde servercertificaat;
- `tx` overeenkomt;
- `request` de hash is van precies het verzoek dat hij verstuurde.

### 6.5 Uitkomsten op de POS

| Situatie | POS | Vervolg |
|---|---|---|
| Geldige getekende autorisatie | **Betaald** | Verzoek uit de outbox. Toestelketen schuift op. |
| Getekende weigering (code) | **Niet betaald** | Klant kan anders betalen. |
| Geen antwoord (LAN weg, timeout, Local Server down) | **Niet betaald — status onbekend** | Nieuwe walletbetalingen worden geblokkeerd (`unresolved_payment`) tot de operator kiest: |
| ↳ `retryPending()` (klant staat er nog) | | Zelfde `tx` opnieuw. Was hij al geautoriseerd, dan komt dezelfde autorisatie terug. Geen dubbele afboeking. |
| ↳ `abandonPending()` (klant is weg) | | Alleen `GET /v1/payments/{tx}`. Bestaat hij niet, dan is hij afgebroken en **niet** aangerekend. Bestaat hij wel, dan komt de autorisatie terug. Er wordt nooit opnieuw geautoriseerd. |

Een POS-herstart verandert niets: outbox, sleutel en keten staan in SQLite.

### 6.6 Kassiers en kassa-PIN (Sprint 7, ADR-0008)

Een toestel wordt eenmalig door een beheerder geregistreerd (§3). Daarna meldt een **medewerker** zich aan met een persoonlijke kassa-PIN van 6 cijfers, die hij in zijn EventOS-profiel instelt (`PUT /me/pos-pin`, met zijn wachtwoord; zwakke PIN's worden geweigerd).

| Endpoint (Local Server, mTLS) | Doel |
|---|---|
| `GET /v1/staff` | Namen van wie deze terminal mag bedienen (geen hashes). |
| `POST /v1/staff/login` `{staff, pin}` | Controleert de PIN (bcrypt) tegen de getekende configuratie, ook zonder internet. Opent de sessie van dit toestel (12 u, één per toestel). Fout: 401 `invalid_pin` met `attempts_left`; na 5 fouten per medewerker of 20 per toestel 5 min `pin_locked`. De PIN en de hash komen nooit in de audit log. |
| `POST /v1/staff/logout` | Sluit de sessie. |
| `GET /v1/device/state` | Modus (`online` / `offline` / `locked`), niet-gesynchroniseerde betalingen van dit toestel, laatste cloudcontact, configuratieversie, sessie. |
| `GET /v1/device/transactions?limit=` | Eigen autorisaties met hun sync-status (`pending` / `synced`). |
| `GET /v1/catalog` | Ook evenement, verkooppunt, terminal, toestel (namen) en de gebruikte categorieën. |

In de cloud wordt `staff` bij de synchronisatie de kassier van de verkoop (`sale.user_id`) als die medewerker de terminal volgens de huidige POS-rechten mag gebruiken. Anders wordt de transactie geboekt (de Local Server heeft het geld al geautoriseerd) en gemarkeerd: `staff_not_allowed`, of `staff_missing` zonder `staff`.

## 7. Limieten (beleid per evenement)

`GET/PUT /organizations/{org}/events/{event}/edge/policy`. Standaardwaarden in `config/eventos.php → edge.policy`:

| Instelling | Standaard | Betekenis |
|---|---|---|
| `max_transaction_amount` | 10000 | Max. per betaling (cent) |
| `wallet_allocation_amount` | 15000 | Max. offline budget per wallet per Local Server |
| `max_wallet_unsynced_amount` | 10000 | Max. niet-gesynchroniseerd per wallet |
| `max_terminal_unsynced_amount` | 250000 | Max. niet-gesynchroniseerd per terminal |
| `allocation_ttl_minutes` | 720 | Levensduur van een allocatie |
| `max_offline_minutes` | 240 | Na zoveel minuten zonder cloudcontact weigert de Local Server elke betaling (mode `locked`) |
| `clock_skew_seconds` | 120 | Toegestane klokafwijking van de POS |

Een gewijzigd beleid wordt pas actief met de volgende getekende configuratie.

## 8. Synchronisatie

Een sync-ronde van de Local Server verloopt zo: **push → heartbeat → configuratie → allocatiestatus → allocaties aanvullen**. Het doorsturen van autorisaties komt eerst.

`POST /edge/sync/batches`:
- **Inhoud**: `{batch: uuid, records: [{device_payload, device_signature, server_payload, server_signature}]}`, maximaal 500 records.
- **Herzenden**: een batch die nog niet bevestigd is, blijft `open` en wordt **met dezelfde uuid en records** opnieuw verstuurd. De cloud geeft dan het opgeslagen resultaat terug.
- **Controles in de cloud**: beide handtekeningen, de binding (`request`-hash, server, event, terminal) en de ketens.
- **Status per record**:

| Status | Betekenis | Voorbeelden van codes |
|---|---|---|
| `accepted` | Geboekt als verkoop met kanaal `offline`: D 2110.W / C 4000 + 2400 + 2200. Bron `offline_transaction`, idempotency key `offline:<tx>`. | — |
| `duplicate` | Al bekend, met identieke inhoud. | — |
| `conflict` | Opgeslagen, maar niet geboekt. De organisator beslist. | `device_revoked`, `allocation_closed`, `allocation_expired`, `currency_mismatch`, `price_mismatch`, `amount_mismatch`, `invalid_qr`, `allocation_exceeded` |
| `rejected` | Niet als transactie opgeslagen en nooit geboekt: vervalst of ongeldig. Wel **in quarantaine** (§8.2), het resultaat bevat `quarantine: <uuid>`. | `malformed`, `tx_reused`, `binding_mismatch`, `invalid_server_signature`, `unknown_device`, `terminal_mismatch`, `invalid_device_signature`, `allocation_unknown` (ontbrekende allocatie), `allocation_mismatch`, `server_seq_reused` |

- **Vlaggen voor controle**: `server_chain_gap`, `server_chain_break`, `device_sequence_reused`, `device_sequence_gap`, `device_chain_break`, `clock_skew`, `future_timestamp`, `staff_missing`, `staff_not_allowed`. Een opgeslagen transactie met vlaggen krijgt een `review`-regel in het afwijkingenregister.

### 8.1 Gedeeltelijke en herhaalde synchronisatie, herstart (Sprint 8)

- **Elk record commit apart.** Valt de cloud weg midden in een batch, dan is een prefix opgeslagen maar bestaat de batch nog niet. De Local Server krijgt geen antwoord en stuurt dezelfde batch opnieuw: het prefix komt terug als `duplicate`, de rest wordt verwerkt. Zo wordt elk record precies één keer geboekt.
- **Herstart van de Local Server**: dezelfde records onder een nieuwe batch-uuid geven `duplicate` (idempotent op `tx`).
- **Laat record**: een record met een `server_seq` onder de kop, waarvan dat nummer nog vrij is, kwam te laat aan (de batch ervoor ging verloren). Het wordt gewoon verwerkt en aan zijn buren gekoppeld (`prev` tegen record `seq-1`, en record `seq+1` moet naar dit record wijzen). De kop verschuift niet. In het resultaat staat `late: true`. Sluit het record beide ketens van het volgende record aan, dan wordt diens `review`-regel met alleen gatvlaggen afgesloten als `gap_filled` (geauditeerd).
- **Gebruikt nummer**: een ander record met een `server_seq` dat al bezet is, wordt geweigerd met `server_seq_reused`. Dat wijst op een fout of manipulatie op de Local Server en gaat naar quarantaine.

### 8.2 Quarantaine en afwijkingenregister

Tabel `edge_sync_anomalies`, ontdubbeld per Local Server op een vingerafdruk. Hetzelfde record opnieuw verhoogt `occurrences`.

| Soort | Inhoud | Afsluiten (persoon, notitie verplicht, `managePos` + `viewFinance`, geauditeerd) |
|---|---|---|
| `quarantine` | Een geweigerd record, **letterlijk bewaard** als bewijs. Daarnaast wat het beweert (tx, bedrag, allocatie, wallet, toestel, seq), alleen ter informatie. | `dismiss`: niet aanrekenen. `reprocess`: het bewaarde record doorloopt opnieuw alle controles (bv. na het herstellen van de oorzaak). Accepted, conflict of al aanwezig wordt `reprocessed`. Opnieuw geweigerd blijft open. |
| `review` | Een opgeslagen transactie met controlevlaggen. | `acknowledge` |

- Een allocatie met records in quarantaine kan niet afgerekend worden. `release` antwoordt `unsynced_transactions` met `quarantined_count` en `quarantined_amount`. De allocatie loopt dan af op de cijfers van de cloud.
- Endpoints: `GET …/edge/anomalies?status=&kind=&server=`, `GET …/edge/anomalies/{id}` (met het record) en `POST …/edge/anomalies/{id}/resolve {action, note}`.

### 8.3 Synchronisatiestatus

`GET …/edge/sync-status` geeft per Local Server:
- de kop in de cloud en de kop die de Local Server meldt in zijn heartbeat (`behind_by`, `local_unsynced`);
- de ontbrekende `server_seq`-reeksen (`gaps`), met de records in quarantaine die een nummer in die reeks claimen;
- het aantal transacties en late records, batches, open quarantaine, reviews en conflicten (aantal en bedrag), en de allocaties per status.

De toestand (`state`) is de eerste die geldt: `revoked`, `never_synced`, `behind`, `gaps`, `attention` of `in_sync`.
- **Prijscontrole in de cloud**: de prijs moet van dat product en die terminal zijn. Ze moest bestaan op het moment van autorisatie (`created_at`) en mag hooguit `max_offline_minutes + 60` minuten vóór de autorisatie afgesloten zijn (de Local Server kan een prijswijziging nog niet gekend hebben).

## 9. Conflicten, afrekenen en reconciliatie

- **Conflicten**: `GET …/edge/transactions?status=conflict`. Afhandelen gebeurt met `POST …/transactions/{tx}/resolve` en `accept` (boeken) of `write_off` (niet ten laste van de wallet: het bedrag keert bij het afrekenen terug naar de bezoeker, de organisator draagt het verlies). Een notitie is verplicht, net als de rechten `managePos` en `viewFinance`.
- **Afrekenen**: zie §5. Een open conflict blokkeert de vrijgave van die allocatie.
- **Reconciliatie op de Local Server**: `local_server reconcile` pusht eerst en vergelijkt dan voor elke allocatie verbruik en aantal met `GET /edge/reconciliation`. Ook de kop van de serverketen wordt vergeleken.
- **Reconciliatie in de cloud**: de financiële reconciliatie (`POST …/finance/reconciliations`) controleert het saldo van 2110 tegen de open allocaties en de geboekte offline verkopen (check `offline_allocations`). Sinds Sprint 8 rapporteert ze ook alles wat lokaal geautoriseerd maar centraal niet geboekt is (check `offline_sync`): open quarantaine, open conflicten en ontbrekende `server_seq`-reeksen. Elk verschil komt in het register van reconciliatieverschillen ([FINANCIAL-ARCHITECTURE.md](FINANCIAL-ARCHITECTURE.md)). Niets wordt automatisch gecorrigeerd ([ADR-0009](adr/0009-no-automatic-correction-of-financial-differences.md)).

## 10. Opslag op de Local Server (SQLite)

WAL, `synchronous=FULL`, één bestand per Local Server. Tabellen:

| Tabel | Inhoud |
|---|---|
| `meta` | Identiteit, token, ketenkop, laatste cloudcontact, `cloud_state` |
| `config` | Getekende configuratie |
| `devices` | Toestellen |
| `allocations` | Getekend document, verbruik, aantal, status |
| `media` | QR-geheimen |
| `transactions` | Beide payloads en handtekeningen, sync-status |
| `batches` | Openstaande en bevestigde sync-batches |
| `audit_log` | Elke beslissing |
| `staff_sessions` | Aangemelde medewerker per toestel, met vervaltijd |
| `pin_attempts` | Mislukte PIN-pogingen en blokkering per toestel en medewerker |

Een autorisatie is pas zichtbaar voor de POS als ze gecommit is. Zo overleeft ze een stroomonderbreking (gesimuleerd met SIGKILL).

## 11. Bekende risico's en grenzen

| Risico | Maatregel / status |
|---|---|
| Local Server gestolen of gecompromitteerd (sleutel, token, QR-geheimen op schijf) | Verlies is begrensd tot de openstaande allocaties en de limieten. Intrekken maakt het token ongeldig. Records na intrekking worden conflicten. Schijfversleuteling of TPM valt buiten deze sprint. |
| Afgebroken verzoek opnieuw ingediend | Een vastgelegd verzoek kan binnen het klokvenster (`clock_skew_seconds`, 120 s) nog door het toestel worden ingediend. Daarvoor zijn de toestelsleutel en een vrije `seq` nodig. `abandonPending` geeft het verzoek niet vrij aan derden. |
| Local Server valt uit zonder standby | POS'en tonen *niet betaald*. Er is geen fallback. Een tweede Local Server (hot standby) valt buiten deze sprint: dat zou een gedeelde of overgedragen allocatie vereisen. |
| Enrollment tijdens internetstoring | Niet mogelijk (ontwerpkeuze). |
| Klok van de Local Server | Allocaties verlopen in de tijd van de cloud. Een verkeerd ingestelde Local Server-klok vangt de cloud op met de vlaggen `clock_skew` en `future_timestamp`. |
| Cash-verkopen bij een volledige storing | Geen onderdeel van dit protocol (geen walletgeld). |

## 12. Testen

| Laag | Wat | Waar |
|---|---|---|
| Cloud | Enrollment, sync, conflicten, afrekenen, terugroepen, onderhoud, tenantgrenzen | `apps/backend/tests/Feature/Edge` |
| Cloud – synchronisatie en reconciliatie (Sprint 8) | Gedeeltelijke synchronisatie en laat record, herhaalde synchronisatie, verkeerde handtekening, dubbele transactie, ontbrekende allocatie, herstart van cloud (midden in een batch) en Local Server, financiële reconciliatie zonder automatische correctie, tenantgrenzen | `apps/backend/tests/Feature/Edge/SyncReconciliationTest.php` |
| Gedeelde vectoren | PHP ↔ Dart: zelfde bytes, hashes, totalen en handtekeningen | `docs/test-vectors/offline-v2.json` |
| Local Server | Autorisatieregels, idempotentie, ketens, limieten, budget | `apps/local-server/test` |
| POS-app (Flutter) | Integratietests QR-scanning, verkoop, offline transacties en herstel na crash, tegen de echte backend en Local Server (`tool/pos_test_env.dart`) | `apps/pos-app/integration_test` |
| End-to-end simulaties | Echte backend, Local Server als proces, drie POS-clients, TCP-proxies die internet en LAN onderbreken (of alleen het antwoord laten wegvallen), SIGKILL. Scenario's: internet valt uit, Local Server valt uit, POS verliest verbinding, POS herstart, dubbele verzending, onderbroken sync, twee terminals op één budget, ingetrokken toestel, tijdslimiet, terugroepen en afrekenen, reconciliatie. | `apps/local-server/tool/simulate.dart` |
