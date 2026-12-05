# EventOS – Operations

> Status: **Sprint 11 – productieklaar gemaakt, nog niet uitgerold.** Een uitrol naar productie gebeurt pas na expliciete goedkeuring (zie [GO-LIVE.md](GO-LIVE.md)). Stap voor stap: [handleiding deployment](manuals/DEPLOYMENT.md).

Dit document beschrijft hoe EventOS in staging en productie draait, hoe het bewaakt wordt en wat er gebeurt als het misgaat.

## 1. Topologie

Eén Docker Compose-stack (`infra/compose/docker-compose.prod.yml`) per omgeving. Productie en staging zijn volledig gescheiden: andere host, database, Redis, secrets, signeersleutels, betaalprovider-account en DNS.

```mermaid
flowchart LR
    Internet((Internet)) -->|80/443| Edge
    subgraph app["netwerk app"]
        Edge["edge (Caddy)<br/>TLS, HSTS, CSP<br/>Portal + Admin (statisch)<br/>on-demand TLS voor klantdomeinen"]
        API["api (php-fpm)"]
        Worker["worker ×N<br/>queue:work"]
        Sched["scheduler<br/>schedule:work"]
    end
    subgraph data["netwerk data (internal: geen internet)"]
        DB[(MariaDB<br/>binlog aan)]
        Redis[(Redis<br/>wachtwoord, AOF, noeviction)]
    end
    Edge -->|FastCGI| API
    API --> DB & Redis
    Worker --> DB & Redis
    Sched --> DB & Redis
```

| Dienst | Image | Taak |
|---|---|---|
| `edge` | `infra/docker/edge.Dockerfile` (Caddy 2.10 + gebouwde Portal en Admin) | TLS (ACME), securityheaders, statische SPA's, FastCGI naar `api`, on-demand certificaten voor geverifieerde klantdomeinen |
| `api` | `infra/docker/backend.Dockerfile` | Laravel achter php-fpm |
| `worker` | idem | `queue:work --timeout=330` (`EVENTOS_WORKERS` replica's) |
| `scheduler` | idem | `schedule:work`: financieel onderhoud, reconciliatie, retentie, heartbeats |
| `migrate` | idem | Eenmalig, profiel `tools`: `migrate --force` |
| `mariadb` | `mariadb:11.4` | Database, binlog aan (voor herstel tot op een tijdstip) |
| `redis` | `redis:7-alpine` | Cache en queue, AOF, `noeviction` (een job mag nooit stil verdwijnen) |

Hardening van de applicatiecontainers: `read_only`, schrijfbare mappen alleen als tmpfs of benoemd volume, `cap_drop: ALL`, `no-new-privileges`, draait als `www-data` (niet root; CI controleert dit). De databank en Redis hangen alleen aan het interne netwerk `data` en publiceren geen poorten.

**Queue.** Alleen pushmeldingen gaan via de queue (grote doelgroepen in batches). De tijdslimieten zijn op elkaar afgestemd: een job duurt maximaal 300 s, de worker stopt na 330 s (`--timeout`) en Redis geeft een job pas na 360 s opnieuw vrij (`REDIS_QUEUE_RETRY_AFTER`). Daardoor wordt een melding die nog bezig is nooit een tweede keer verstuurd. Geldbewegingen lopen niet via de queue: die zijn synchroon en transactioneel.

**Reverse proxy.** Caddy geeft het echte client-IP en het HTTPS-schema via FastCGI door (`REMOTE_ADDR`, `HTTPS`). Laravel heeft dus geen `trustProxies` nodig. Zet er nooit een tweede proxy vóór zonder `trusted_proxies` in Caddy, anders zien rate limits, de Admin-IP-allowlist en de auditlog het IP van de proxy.

**Platform Admin.** Caddy weigert de admin-host buiten `EVENTOS_ADMIN_ALLOW_CIDRS` met een 404. De API controleert daarnaast `EVENTOS_ADMIN_IP_ALLOWLIST` (twee lagen).

**Staging** gebruikt dezelfde stack met de overlay `docker-compose.staging.yml`: één worker, kleinere MariaDB en Mailpit in plaats van echte mail. Staging draait altijd met de sandbox-betaalprovider en nooit met productiedata.

## 2. Configuratie en secrets

| Wat | Waar | Opmerking |
|---|---|---|
| Compose-instellingen (hosts, imagetag, DB-wachtwoorden) | `infra/compose/.env` (uit `prod.env.example`) | `chmod 600`, niet in git |
| Laravel-instellingen | `/etc/eventos/backend.env` (uit `apps/backend/.env.example`) | `chmod 600`, eigenaar root |
| Back-upsleutel (privé, age) | **Niet** op de server: in de kluis (bv. 1Password, offline) | De server kent alleen de publieke sleutel (`EVENTOS_BACKUP_RECIPIENT`) |
| Snapshot-signeersleutel (offline betalingen) | `EVENTOS_SNAPSHOT_SIGNING_KEY` | `php artisan eventos:signing-key`. Een wissel vraagt een nieuwe configuratie op alle Local Servers |
| Betaalprovider | `EVENTOS_PAYMENT_PROVIDER` + providersleutels | Sandbox wordt in productie geweigerd |

Secrets staan nooit in een image, in git of in een log. In CI zoekt gitleaks naar gelekte secrets (`.github/workflows/security.yml`, `.gitleaks.toml`). Rotatie: zie [SECURITY-REVIEW.md](SECURITY-REVIEW.md) §5.

**Deploy-gate.** `php artisan eventos:launch:check` controleert de configuratie: debug uit, https, secure cookies, geen sandbox-betalingen, signeersleutel, sterk DB-wachtwoord, async queue, mail, logging, back-upsleutel, healthtoken, TLS-ask-token en openstaande migraties. Bij een blokkerende fout is de exitcode 1. Een uitrol gaat alleen door als deze controle slaagt.

## 3. Monitoring en alerting

### 3.1 Health endpoint

`GET /api/v1/health`

- **Zonder token** (of met een fout token): alleen liveness, `{"status":"ok"}` (200) of `fail` (503). Er lekt niets uit.
- **Met de header `X-Health-Token: $EVENTOS_HEALTH_TOKEN`**: het volledige rapport. Het geeft 503 zodra een controle `fail` geeft, zodat elke uptime-monitor (UptimeRobot, Better Stack, Grafana Synthetic) er zonder extra logica op kan alarmeren.

| Controle | `warn` | `fail` |
|---|---|---|
| `database`, `cache`, `storage` | – | niet bereikbaar of niet schrijfbaar |
| `queue` | achterstand > `EVENTOS_HEALTH_MAX_QUEUE_BACKLOG` (1000) of mislukte jobs > `EVENTOS_HEALTH_MAX_FAILED_JOBS` (0) | queue niet bereikbaar |
| `finance` | open reconciliatieverschillen > 0 | – |
| `heartbeat_scheduler` | – | ouder dan 5 min |
| `heartbeat_backup` | – | ouder dan 26 u |
| `heartbeat_reconciliation` | – | ouder dan 26 u |
| `heartbeat_privacy_prune` | – | ouder dan 26 u |
| `heartbeat_restore_test` | – | ouder dan 32 dagen |

Het rapport bevat alleen tellingen en leeftijden: geen persoonsgegevens, geen bedragen per klant en geen configuratiewaarden. Een fout toont alleen de klassenaam van de exception, want foutmeldingen kunnen hostnamen bevatten. De grens van elke heartbeat is instelbaar met `EVENTOS_HEARTBEAT_*_MAX_MINUTES`. De waarde `0` betekent "niet bewaakt in deze omgeving", bijvoorbeeld voor de restore-test op staging.

**Aanbevolen monitors**

1. Liveness elke minuut per host: `https://api…/api/v1/health`.
2. Het detailrapport elke 5 minuten, met de token, vanuit een monitor die headers ondersteunt. Een `warn` (financiële verschillen, achterstand in de queue) gaat als melding naar het financiële team, een `fail` als page naar de dienstdoende.
3. TLS-vervaldatum van de api-, portal- en admin-host (Caddy vernieuwt automatisch, de monitor vangt een stille fout op).

### 3.2 Logging

- De applicatiecontainers schrijven **JSON naar stderr** (`LOG_CHANNEL=stderr`, Monolog `JsonFormatter`). Een logcollector (Loki, Vector, Better Stack, CloudWatch) haalt de logs uit Docker. Er staan geen logbestanden in de container (read-only).
- Caddy logt toegangsverzoeken in JSON naar stdout.
- Logs bevatten geen wachtwoorden, tokens of kaartgegevens (EventOS verwerkt geen kaartgegevens; die blijven bij de betaalprovider).
- Bewaartermijn bij de collector: 30 dagen (operationeel). Wie wat deed, staat duurzaam in de **auditlog** in de database (append-only, zie [SECURITY-REVIEW.md](SECURITY-REVIEW.md) §6).

### 3.3 Alerting

| Bron | Mechanisme |
|---|---|
| Health endpoint | Uptime-monitor (zie hierboven) |
| Kritieke applicatiefouten | `LOG_CHANNEL=stack`, `LOG_STACK=stderr,slack`, `LOG_SLACK_WEBHOOK_URL`, `LOG_SLACK_LEVEL=critical`. Laravel stuurt `critical` en hoger naar Slack |
| Financiële verschillen | De dagelijkse reconciliatie (`eventos:finance:maintain --reconcile`, 04:30) registreert verschillen en logt ze als `critical`. Het health-rapport geeft `warn` zolang er open verschillen zijn |
| Back-up of restore-test mislukt | Er komt geen heartbeat, dus het health-rapport faalt na 26 u (back-up) of 32 dagen (restore-test) |
| Queue | Mislukte jobs of een te grote achterstand geven een `warn` in het health-rapport |

### 3.4 Geplande taken

De `scheduler`-container voert ze uit (`routes/console.php`):

| Taak | Wanneer | Doel |
|---|---|---|
| `eventos:finance:maintain` | elke 5 min | Verlopen betaalintenties opvolgen bij de provider, webhooks opnieuw verwerken |
| `eventos:finance:maintain --reconcile` | dagelijks 04:30 | Volledige reconciliatie per organisatie + heartbeat `reconciliation` |
| `eventos:billing:expire-trials` | elk uur | Proefperiodes beëindigen |
| `eventos:usage:snapshot` | dagelijks 00:20 | Gebruik per klant (facturatievoorbereiding) |
| `eventos:privacy:prune` | dagelijks 03:40 | Bewaartermijnen toepassen ([GDPR.md](GDPR.md) §3) + heartbeat |
| `eventos:ops:heartbeat scheduler` | elke minuut | Bewijst dat de scheduler draait |

Back-up en restore-test draaien via **cron op de host** (en niet in de scheduler), omdat ze de database van buitenaf benaderen en de back-upsleutel niet in de containers mag staan:

```cron
# /etc/cron.d/eventos  (root)
15 * * * *  root  BACKUP_RECIPIENT=age1… BACKUP_REMOTE=s3:eventos-backups /opt/eventos/infra/scripts/backup.sh >> /var/log/eventos-backup.log 2>&1
30 5 1 * *  root  BACKUP_IDENTITY=/root/.config/eventos/restore-key.txt /opt/eventos/infra/scripts/restore-test.sh >> /var/log/eventos-restore-test.log 2>&1
```

> Bewaar de privésleutel voor de maandelijkse automatische restore-test bij voorkeur op een **aparte restore-host**, niet op de productiehost. Alleen als dat niet kan, zet je hem op de productiehost in een map die enkel root kan lezen. Dat risico moet dan gedocumenteerd en aanvaard worden.

## 4. Back-ups en restore-test

`infra/scripts/backup.sh`

1. Maakt een dump met `mariadb-dump --single-transaction` (consistent, zonder locks). Routines en de append-only triggers van de auditlog en de ledger zitten in de dump.
2. Comprimeert met gzip en versleutelt met **age** naar de publieke sleutel. De privésleutel staat niet op de server.
3. Zet een SHA-256 naast elk bestand. Optioneel kopieert rclone de back-up naar off-site object storage (`BACKUP_REMOTE`: andere provider of regio, met object lock en lifecycle van 35 dagen).
4. Houdt lokaal 7 dagen bij (`BACKUP_KEEP_DAYS`).
5. Pas als alles gelukt is, zet het script de heartbeat `backup`.

Ook de publieke bestanden (logo's en afbeeldingen van organisatoren) gaan mee als versleuteld tar-bestand (`BACKUP_FILES=1`).

`infra/scripts/restore-test.sh` (maandelijks, en verplicht vóór go-live)

- Zet de nieuwste back-up terug in een **scratch-database**.
- Controleert dat elke tabel van het live schema bestaat en dat de append-only triggers terug zijn.
- Draait `eventos:finance:reconcile` op de herstelde kopie. Dat commando doet geen providercalls, stuurt geen meldingen en zet geen heartbeat. Het aantal open verschillen moet gelijk zijn aan dat van de live data.
- Verwijdert daarna de scratch-database, trekt de tijdelijke rechten in en zet de heartbeat `restore_test`.

De CI-workflow `operations.yml` draait dezelfde back-up en restore-test bij elke wijziging aan de scripts, tegen een echte MariaDB.

## 5. Disaster recovery

| Doel | Waarde | Hoe |
|---|---|---|
| **RPO** (maximaal dataverlies) | ≤ 1 uur, en minder als de datavolume overleeft | Back-up elk uur, off-site. Overleeft het datavolume, dan kan je met de binlogs herstellen tot vlak voor het incident |
| **RTO** (tijd tot herstel) | ≤ 2 uur | Nieuwe host + compose + restore van ±30 min, plus DNS en controle |

Offline betalingen tijdens een cloudstoring gaan door op de Local Server, binnen de vooraf gereserveerde budgetten (zie [OFFLINE-PROTOCOL.md](OFFLINE-PROTOCOL.md)). De Local Server bewaart alles en synchroniseert na herstel. Na een restore naar een **ouder** tijdstip sturen Local Servers batches die de cloud al als bevestigd kende opnieuw. De idempotente synchronisatie verwerkt elke transactie precies één keer.

### 5.1 Runbook: database of host verloren

1. **Stoppen en melden.** Zet de statuspagina op "storing". Laat Local Servers doorwerken: zij gaan automatisch in offline modus.
2. **Nieuwe host** met Docker volgens de [handleiding deployment](manuals/DEPLOYMENT.md) §2–3, met dezelfde `EVENTOS_VERSION`.
3. **Secrets** terugzetten uit de kluis (`.env`, `backend.env`, dezelfde `APP_KEY` en snapshot-signeersleutel). Met een andere `APP_KEY` zijn de versleutelde kolommen niet meer leesbaar.
4. Start alleen de database: `docker compose … up -d mariadb redis`.
5. **Restore**:
   ```bash
   BACKUP_IDENTITY=/secure/age-key.txt infra/scripts/restore.sh /var/backups/eventos/eventos-db-<stamp>.sql.gz.age eventos --replace
   ```
   Het script weigert te herstellen bij een checksumfout. Een bestaande database overschrijft het alleen met `--replace`.
6. Optioneel: herstel tot een tijdstip met de binlogs van het oude volume (`mariadb-binlog --start-datetime=<tijd van de dump> … | mariadb`).
7. Draai de migraties (`run --rm migrate`) en start de rest van de stack.
8. **Controle**:
   - `php artisan eventos:launch:check`
   - `php artisan eventos:finance:reconcile --fail-on-discrepancies`
   - het health-rapport
9. Laat de Local Servers synchroniseren en bekijk het verschillenregister in het Platform Admin (Financiën). Elk verschil volgt het auditbare proces in [FINANCIAL-CONTROLS.md](FINANCIAL-CONTROLS.md) §5. Er wordt nooit iets automatisch gecorrigeerd.
10. Schrijf een post-mortem binnen 5 werkdagen.

### 5.2 Runbook: andere incidenten

| Incident | Eerste actie |
|---|---|
| Lek of vermoeden van een gelekt secret | Roteer het secret (§2). Bij `APP_KEY`: geplande rotatie met `APP_PREVIOUS_KEYS`. Trek tokens in (`personal_access_tokens`), lees de auditlog na en meld een datalek binnen 72 u (zie [GDPR.md](GDPR.md) §7) |
| Betaalprovider onbereikbaar | Online opwaarderen faalt veilig: er wordt geen saldo toegekend zonder bevestiging. Verkoop met bestaand saldo gaat door. `maintain` volgt verlopen intenties op zodra de provider terug is |
| Queue loopt achter | Schaal op met `EVENTOS_WORKERS`. Controleer `failed_jobs` en herstart mislukte jobs alleen na analyse (`queue:retry <id>`) |
| Local Server gestolen of gecompromitteerd | Trek hem in via de API (`…/edge/servers/{server}/revoke`) en roep de allocaties terug (`…/edge/allocations/{allocation}/recall`). Zie de [handleiding Local Server](manuals/LOCAL-SERVER.md) §6 |
| Certificaat niet vernieuwd | Lees de Caddy-logs. Poort 80 moet bereikbaar zijn voor de ACME HTTP-challenge |

## 6. Capaciteit

Zie [PERFORMANCE.md](PERFORMANCE.md). Kort: één app-host met 8 php-workers verwerkte in de loadtest 57 walletverkopen per seconde (p95 226 ms, 0% fouten). Schaal horizontaal met extra `api`-replica's achter de edge en `EVENTOS_WORKERS` voor de queue. MariaDB schaal je verticaal.
