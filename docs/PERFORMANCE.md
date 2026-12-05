# EventOS – Performance en capaciteit

> Status: **Sprint 11.** De metingen zijn indicatief: ze liepen in een ontwikkelcontainer (4 vCPU, 16 GB) waarin k6, PHP en MariaDB samen draaiden. Herhaal ze op staging met de echte topologie vóór go-live (zie [GO-LIVE.md](GO-LIVE.md)).

## 1. Samenvatting

| Scenario | Resultaat |
|---|---|
| **Gelijktijdige POS-verkopen (cloud-API)**: 64 kassiers, elk een eigen token en terminal, 40 wallets waarop gelijktijdig wordt afgerekend, 60 s | **3.523 verkopen, 57/s · p95 226 ms · p99 470 ms · 0% fouten** · elk bedrag exact geboekt · reconciliatie zonder verschillen |
| **Local Server online**: 8 toestellen × 40 betalingen | 320/320 goedgekeurd · 60/s · p95 170 ms |
| **Local Server offline** (cloud onbereikbaar) | 320/320 goedgekeurd · 62/s · p95 167 ms |
| **Inhaalsynchronisatie** na de storing | 320 offline betalingen in 5,8 s (55/s) · 640 cloudtransacties · reconciliatie in balans |
| **Volledige reconciliatie** (11 controles) | 0,26 s op de testdataset |
| **Concurrency-suite** (echte parallelle processen tegen MariaDB) | 9/9, waaronder de nieuwe deadlocktest |

Volledig rapport van de Local Server-test: [simulations/local-server-load-report.md](simulations/local-server-load-report.md).

## 2. Gevonden en opgelost: deadlocks in de ledger

De eerste loadtest gaf **1% HTTP 500**. De oorzaak waren deadlocks in `LedgerService`:

1. **Kopregel van de hash-chain.** `INSERT IGNORE` op een bestaande rij in `ledger_chain_heads` neemt een gedeelde lock. De daaropvolgende `SELECT … FOR UPDATE` moet die opwaarderen naar een exclusieve lock. Twee verkopen van dezelfde organisatie wachtten zo op elkaar.
2. **Projectie naar walletrekeningen.** Dezelfde S→X-opwaardering bij het aanmaken van rekeningen.
3. **Race bij het aanmaken van rekeningen** onder REPEATABLE READ. Na het wachten op een lock zag een transactie een rij die een andere net had aangemaakt niet, en probeerde ze die opnieuw aan te maken.

**Fix:** eerst locken (`lockForUpdate`), alleen bij afwezigheid aanmaken (`insertOrIgnore`) en daarna opnieuw locken met een *locking read*, die altijd de actuele rij ziet. Regressietest: `tests/Concurrency/ConcurrentPaymentsTest::test_simultaneous_sales_on_different_wallets_and_terminals_never_deadlock` (12 wallets en 12 terminals tegelijk; vóór de fix faalden 5 van de 12). De herhaalde loadtest gaf 0% fouten.

De volgorde van de locks per verkoop staat in `Pos/Actions/RecordSale.php`: wallet → terminal → producten (gedeeld) → prijzen → kop van de ledger-chain. Elke nieuwe geldbeweging moet dezelfde volgorde aanhouden.

## 3. Loadtests uitvoeren

### 3.1 Cloud-API (k6)

```bash
infra/load/run-local.sh 64 60s
```

Wat het script doet:

- maakt een verse database (`eventos_sim`), 40 wallets en N kassiers met elk een token;
- start de API met 8 workers en draait k6 in Docker (`infra/load/k6/pos-sales.js`);
- controleert daarna het geld: het aantal verkopen, de som van de walletsaldi en de reconciliatie.

Drempels (de test faalt erboven): fouten < 1%, p95 < 500 ms, p99 < 1500 ms. `infra/load/out/` bevat tokens en staat daarom in `.gitignore`.

Op **staging** (nooit tegen productie):

```bash
php artisan eventos:edge:simulation-setup --cashiers=64 --credits=100000,100000 | tail -n1 > setup.json
```

```bash
k6 run -e BASE_URL=https://api.staging.example -e SETUP=setup.json -e DURATION=5m infra/load/k6/pos-sales.js
```

Elke virtuele kassier wacht gemiddeld 1 s tussen klanten (`THINK`). De limiet van 240 verzoeken per minuut per gebruiker is een bewuste bescherming. Meer belasting simuleer je met meer kassiers, niet met snellere.

### 3.2 Local Server en offline sync

```bash
cd apps/local-server && dart run tool/load_offline.dart --backend ../backend --database eventos_sim
```

Drie fasen (online, offline, inhalen) met echte processen. Het rapport komt in `build/load-report.md`.

## 4. Capaciteitsinschatting

Een groot festival met 40 bars × 4 kassa's = 160 terminals, die op een piek elk één klant per 10 s afrekenen, levert **16 verkopen per seconde**. De gemeten 57/s op 4 vCPU geeft dus ruim 3× marge. Bovendien lopen kassa's in productie via de Local Server, die online verkopen in batches doorstuurt.

| Knop | Effect |
|---|---|
| `api`-replica's of meer php-fpm-workers (`pm.max_children`) | Lineair zolang MariaDB niet de bottleneck is |
| MariaDB `innodb_buffer_pool_size` (`MARIADB_BUFFER_POOL`) | ±60% van het RAM van de datahost |
| `EVENTOS_WORKERS` | Doorvoer van de pushmeldingen |

De serialisatie per wallet (row lock) is bewust: twee gelijktijdige verkopen op dezelfde wallet kunnen nooit samen het saldo overschrijden. Een enkele wallet verwerkt daardoor ±1 verkoop per 5–10 ms. Voor één persoon is dat nooit een beperking.

## 5. Database-indexen

Nagekeken in Sprint 11. Alle tenantgebonden tabellen hebben samengestelde indexen die met `organization_id` (of `event_id`) beginnen. Die passen bij de tenant-scope die elke query automatisch krijgt. De belangrijkste toegangspaden:

| Pad | Index |
|---|---|
| Walletsaldo bij verkoop | `wallet_accounts (wallet_id, type)` uniek |
| Idempotentie | `sales (organization_id, idempotency_key)`, `topups (wallet_id, idempotency_key)`, `refunds (wallet_id, idempotency_key, payment_intent_id)`: alle drie uniek |
| Bonnummers | `sales (terminal_id, number)` uniek; het volgende nummer komt uit `terminals.last_sale_number` onder row lock (geen MAX-query) |
| Historiek per wallet, terminal, verkooppunt of kassier | `sales (wallet_id, id)`, `(terminal_id, id)`, `(point_of_sale_id, id)`, `(user_id, id)`; `wallet_ledger (wallet_id, id)` |
| Tenant-scope en samengestelde foreign keys | `(organization_id, …)` op elke tenanttabel: een rij kan alleen verwijzen naar een rij van dezelfde organisatie |
| Hash-chain | `ledger_chain_heads (organization_id)` primary key |
| Toegangsregister (GDPR) | `pdal_subject_index`, `pdal_organization_index`, `occurred_at` |
| Retentie van de auditlog | `audit_logs (created_at)`: **nieuw in Sprint 11**, zodat de dagelijkse IP-minimalisatie niet de hele tabel doorloopt |

Voor de paden van de loadtest ontbrak geen index. Eén index ontbrak wel: die voor de retentietaak op `audit_logs`, en die is toegevoegd. De slow query log staat aan in de productiestack (`long-query-time=1`, bestand `slow.log` op het databasevolume). Bekijk hem na het eerste evenement.

**Bekend en aanvaard.** Laravel leest per request één keer de kolommen van een model met `$guarded` uit `information_schema` (±0,25 ms per modelklasse). Die lijst cachen zou na een migratie stil attributen kunnen laten wegvallen, en dat risico weegt zwaarder dan de winst.

## 6. Queue

Alleen pushmeldingen lopen asynchroon. Geld loopt nooit via de queue. Een melding naar een grote doelgroep wordt in batches verstuurd binnen één job: maximaal 300 s, 3 pogingen, backoff 30 s en 120 s. De worker heeft `--timeout=330` en Redis `retry_after=360`. Zo pakt geen tweede worker een job op die nog loopt, en krijgt geen bezoeker een melding twee keer. Redis draait met `noeviction`: bij een vol geheugen weigert Redis nieuwe jobs (zichtbaar in de logs en de health-check) in plaats van stil jobs te laten verdwijnen.

## 7. Offline sync

Een Local Server stuurt batches van maximaal 200 records. De cloud verwerkt elk record idempotent op `(device, seq)`. De inhaalsnelheid van 55/s betekent dat een storing van een uur op een groot festival (16/s × 3600 = ±58.000 betalingen) in ongeveer 18 minuten is ingehaald, terwijl de verkoop gewoon doorloopt.
