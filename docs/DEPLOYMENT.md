# EventOS – Deploymentarchitectuur

> Status: **Voorstel Sprint 0** · Docker · Linux VPS · Nginx · GitHub Actions

> **Sprint 11:** gebouwd is een eenvoudigere eerste versie van dit ontwerp: één Docker Compose-stack per omgeving met **Caddy** als edge (TLS via ACME, ook on-demand voor klantdomeinen) in plaats van Nginx, MariaDB met binlog, Redis, versleutelde back-ups (age) met een automatische restore-test, en monitoring via `/health` met heartbeats. Wat hieronder over replica's, meerdere app-VPS'en en Prometheus/Grafana staat, blijft het groeipad. Actueel: [OPERATIONS.md](OPERATIONS.md), [handleiding deployment](manuals/DEPLOYMENT.md), [GO-LIVE.md](GO-LIVE.md).

## 1. Omgevingen

| Omgeving | Doel | Infrastructuur | Data | PSP | Toegang |
|---|---|---|---|---|---|
| `local` | Ontwikkeling | docker compose op laptop | Seeders / fake | Mock / PSP-testmode | Ontwikkelaar |
| `ci` | Geautomatiseerde tests | GitHub Actions services (MariaDB, Redis) | Efemeer | Mock | CI |
| `test` (staging/sandbox) | Acceptatie, demo's, tenant-sandbox, loadtests | Eigen VPS'en, eigen netwerk | Fictief of geanonimiseerd | PSP-testmode | Team + tenants (sandbox) |
| `production` | Live | Eigen VPS'en, eigen netwerk, eigen provider-project | Echt | PSP-live | Beperkt, geaudit |

**Harde scheiding test ↔ productie:** aparte servers, databases, Redis, object-storage-buckets, DNS-zones (`*.test.eventos.example` vs `*.eventos.example`), secrets, signing keys (device CA, config key), PSP-accounts, API-key-prefixen (`eos_test_` / `eos_live_`) en GitHub Environments met aparte goedkeuringsregels. Een POS-toestel is altijd geënrolleerd in precies één omgeving.

## 2. Productietopologie (MVP)

```mermaid
flowchart TB
    Internet((Internet)) --> LB

    subgraph Prod["Productie – EU-datacenter (privé-netwerk)"]
        LB[Edge VPS<br/>Nginx: TLS, HTTP/2, rate limits,<br/>statische SPA's]
        subgraph App["App VPS ×2"]
            API1[api: php-fpm]
            API2[api: php-fpm]
            WK[worker: Horizon]
            SY[sync-ingest worker]
            SCH[scheduler]
        end
        subgraph Data["Data VPS"]
            DB1[(MariaDB primary)]
            DB2[(MariaDB replica)]
            RD[(Redis<br/>AOF aan)]
        end
        LB --> API1
        LB --> API2
        API1 --> DB1
        API2 --> DB1
        WK --> DB1
        SY --> DB1
        API1 --> RD
        WK --> RD
        DB1 -. replicatie .-> DB2
    end

    DB1 -->|mariabackup + binlogs, versleuteld| OS[(Object storage<br/>andere provider/regio,<br/>object lock)]
    App --> OBS[Monitoring:<br/>Sentry, Prometheus/Grafana, Loki]
```

| Rol | Spec (indicatief MVP) | Aantal |
|---|---|---|
| Edge (Nginx, SPA's) | 2 vCPU / 4 GB | 1 (+ floating IP voor failover) |
| App (api, workers) | 8 vCPU / 16 GB | 2 |
| Data (MariaDB primary) | 8 vCPU / 32 GB, NVMe | 1 |
| Data (MariaDB replica + Redis replica) | 8 vCPU / 32 GB | 1 |
| Monitoring | 4 vCPU / 8 GB | 1 |

Groeipad: extra app-VPS'en horizontaal; MariaDB verticaal + replica's; later Galera of managed MariaDB; ProxySQL/MaxScale voor read/write-splitting.

## 3. Containers

Eén backend-image (`ghcr.io/<org>/eventos-backend:<git-sha>`), meerdere rollen via command:

| Container | Command | Opmerking |
|---|---|---|
| `api` | `php-fpm` | Achter Nginx (FastCGI) |
| `worker` | `php artisan horizon` | Queues: `default`, `webhooks`, `notifications`, `payments` |
| `sync-ingest` | `php artisan horizon --supervisor=sync` | Dedicated, hoogste prioriteit |
| `scheduler` | `php artisan schedule:work` | Exact één instantie (lock) |
| `nginx` | Nginx + statische builds portal/admin | Admin op aparte vhost met IP-allowlist |
| `mariadb`, `redis` | Officiële images, gepind op digest | Alleen op data-VPS, alleen privé-netwerk |

Images: multi-stage, non-root, read-only rootfs, geen dev-dependencies, OPcache + JIT, gescand met Trivy, ondertekend met cosign, SBOM bijgevoegd.

## 4. CI/CD (GitHub Actions)

```mermaid
flowchart LR
    PR[Pull request] --> CI[CI per gewijzigde app:<br/>lint, static analysis, tests,<br/>deptrac, contract tests, security scans]
    CI --> M[Merge naar main]
    M --> B[Build & push images<br/>+ SPA-builds + SBOM + signing]
    B --> T[Deploy test<br/>automatisch]
    T --> S[Smoke + E2E tests op test]
    S --> A{Goedkeuring<br/>GitHub Environment 'production'}
    A --> P[Deploy productie<br/>blue/green]
    P --> V[Smoke tests + monitoring]
```

- **Migraties**: expand–migrate–contract; uitgevoerd door een aparte one-off container met `eventos_migrator`-gebruiker vóór het omschakelen van de app; nooit destructieve migraties in dezelfde release als de code die de oude kolom niet meer gebruikt.
- **Zero-downtime**: blue/green per app-VPS; Nginx-upstream wisselen na health-check (`/health/ready` controleert DB, Redis, queue).
- **Deploy-freeze**: tijdens live events van een tenant kan een freeze-window gezet worden (geen productie-deploys behalve hotfixes met dubbele goedkeuring).
- **Mobiele apps**: Flutter-builds in CI; POS via MDM / private Play-track; Visitor App via App Store / Play Console (incl. white-label flavors); gefaseerde uitrol.
- **Local Server**: native binary + Docker-image per release, ondertekend; update alleen vóór/na een event, nooit tijdens (de LS weigert updates terwijl event `live` is, behalve geforceerd).

## 5. Netwerk en Nginx

- Publiek alleen 80 (redirect) en 443. SSH via bastion/VPN of IP-allowlist.
- Vhosts: `api.`, `device.`, `hooks.`, `portal.`, `admin.` (+ `admin-api.`), white-label hosts via `server_name` map + ACME.
- Rate limiting (`limit_req`) per vhost, ruimer voor `device.`; maximale bodygrootte per vhost (sync-batches groter).
- TLS 1.2/1.3, OCSP stapling, HSTS preload; mTLS-verificatie op `device.` voor Local Servers (client-CA per omgeving).
- Security headers centraal in Nginx (CSP per SPA).

## 6. Back-ups en disaster recovery

| Item | Methode | Frequentie | Bewaring |
|---|---|---|---|
| MariaDB volledig | `mariabackup` → versleuteld → object storage (andere provider/regio) | Dagelijks | 35 dagen + maandelijks 12 maanden |
| MariaDB binlogs (PITR) | Continu verzonden | Elke 5 min | 35 dagen |
| Ledger-hashankers | WORM / object lock | Elk uur | 10 jaar |
| Object storage (bestanden, exports) | Replicatie naar 2e locatie | Continu | Volgens retentiebeleid |
| Redis | AOF + RDB (niet kritisch: herbouwbaar) | — | 7 dagen |
| Configuratie / IaC | Git | — | — |

**Doelen:** RPO ≤ 5 minuten (cloud), RTO ≤ 2 uur. Doordat POS-toestellen en Local Servers hun envelopes bewaren tot cloud-ack + 7 dagen, kunnen transacties van na het laatste herstelpunt opnieuw gesynchroniseerd worden → **effectieve RPO voor verkopen ≈ 0**. Restore-oefening maandelijks op de test-omgeving.

## 7. On-site deployment (Local Server)

```mermaid
flowchart LR
    subgraph Site[Eventlocatie]
        AP1[Wifi AP / switch] --- POSa[POS ×N]
        AP1 --- LSa[Local Server primair]
        AP1 --- LSb[Local Server standby]
        LSa --- R[Router: 4G/5G + glasvezel/sat]
    end
    R -->|uitgaand mTLS| Cloud[(EventOS Cloud)]
```

- Hardware: mini-PC (x86_64 of ARM64), SSD, UPS; optioneel tweede LS als warme standby (replicatie van LS-journaal).
- Provisioning: image met LS-binary als systemd-service of Docker; event-specifiek certificaat en config gedownload bij voorbereiding (vóór het event, met internet).
- Netwerk: apart VLAN voor POS, geen gastnetwerk; LS adverteert zich via vaste IP/DNS in het LAN (geen mDNS-vertrouwen zonder mTLS).
- Monitoring: LS stuurt heartbeats naar de cloud en toont een lokaal statusdashboard (alleen LAN, beveiligd).

## 8. Observability

- **Logs**: JSON naar stdout → Promtail → Loki; correlatie via `request_id`, `tenant_id`, `device_id`, `tx_uuid`.
- **Metrics**: Prometheus (php-fpm, Nginx, MariaDB, Redis exporters, Horizon queue depth, sync lag per event, ledger-boekingen/s).
- **Tracing**: OpenTelemetry (fase 2).
- **Errors**: Sentry (backend, SPA's, Flutter) met PII-scrubbing.
- **Uptime**: externe checks op alle vhosts; statuspagina voor tenants.
- **Eventdashboard**: live overzicht per event (toestellen online/offline, outbox-diepte, conflicten).

## 9. Hosting en compliance

- EU-datacenter (bv. Hetzner of OVH), back-ups bij een **andere** EU-provider.
- Verwerkersovereenkomsten met alle subverwerkers (hosting, PSP, e-mail, Sentry).
- Infrastructure as Code (Terraform/OpenTofu + Ansible) in `infra/` vanaf Sprint 1–2.
