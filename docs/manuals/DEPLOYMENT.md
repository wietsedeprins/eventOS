# Handleiding deployment

Stap voor stap EventOS uitrollen naar **staging** of **productie** met Docker Compose. De achtergrond (topologie, monitoring, back-ups, DR) staat in [OPERATIONS.md](../OPERATIONS.md).

> **Een productie-uitrol gebeurt nooit automatisch.** Ze vraagt de expliciete goedkeuring van de product owner en een volledig afgevinkte [GO-LIVE.md](../GO-LIVE.md). Oefen elke stap eerst op staging.

## 1. Voorwaarden

- Een Linux-host (Debian 12 of Ubuntu 24.04) met Docker 24+ en Compose v2. Indicatief voor productie: 8 vCPU, 32 GB RAM, NVMe. Voor staging volstaat 2 vCPU en 4 GB.
- DNS-records (A/AAAA) naar de host voor de API-, Portal- en Admin-host.
- Firewall: alleen 80 en 443 open (plus SSH vanaf beheernetwerken).
- `age` en (optioneel) `rclone` op de host voor de back-ups.
- De images `eventos-backend:<versie>` en `eventos-edge:<versie>`. CI bouwt ze ter controle (`.github/workflows/operations.yml`), maar **publiceert ze nog niet** naar een register. Tot dat ingericht is, bouw je ze op de host (§2, stap *Images*). Gebruik altijd een **onveranderlijke tag** (bv. de commit-hash), nooit `latest`.

## 2. Eerste installatie

```bash
sudo git clone https://github.com/<org>/eventOS.git /opt/eventos && cd /opt/eventos
```

Voer alle volgende commando's uit vanuit `/opt/eventos`, de root van de repository. Controleer dat je een versie hebt waarin de productiestack zit: `ls infra/compose/prod.env.example` moet het bestand tonen. Zo niet, check dan de juiste release of branch uit (`git checkout <tag>`).

**Compose-instellingen:**

```bash
cp infra/compose/prod.env.example infra/compose/.env && chmod 600 infra/compose/.env
```

Vul in:

| Variabele | Waarde |
|---|---|
| `EVENTOS_VERSION` | De releasetag |
| Hosts | `EVENTOS_API_HOST`, `EVENTOS_PORTAL_HOST`, `EVENTOS_ADMIN_HOST` |
| `ACME_EMAIL` | Contactadres voor de TLS-certificaten |
| `EVENTOS_ADMIN_ALLOW_CIDRS` | Netwerken van kantoor of VPN |
| `EVENTOS_TLS_ASK_TOKEN` | Willekeurig, ≥ 32 tekens |
| Databank en Redis | `DB_PASSWORD`, `MARIADB_ROOT_PASSWORD`, `REDIS_PASSWORD`: willekeurig, ≥ 24 tekens |

Genereer wachtwoorden met `openssl rand -base64 32`. Voor staging gebruik je `staging.env.example`.

**Laravel-instellingen:**

```bash
sudo install -d -m 700 /etc/eventos && sudo cp apps/backend/.env.example /etc/eventos/backend.env && sudo chmod 600 /etc/eventos/backend.env
```

Vul minstens in:

| Variabele | Waarde |
|---|---|
| `APP_ENV`, `APP_DEBUG`, `APP_URL` | `production`, `false`, `https://<api-host>` |
| `APP_KEY` | `base64:` + `openssl rand -base64 32` |
| `EVENTOS_PORTAL_URL` | `https://<portal-host>` |
| `DB_PASSWORD`, `REDIS_PASSWORD` | Zelfde waarden als in `infra/compose/.env` |
| `SESSION_SECURE_COOKIE`, `SESSION_DOMAIN`, `SANCTUM_STATEFUL_DOMAINS` | `true`, de Portal- en Admin-host |
| `QUEUE_CONNECTION`, `CACHE_STORE`, `SESSION_DRIVER` | `redis` |
| `MAIL_*` | Je SMTP-dienst |
| `EVENTOS_PAYMENT_PROVIDER` | De productieprovider (**niet** `sandbox`) plus zijn sleutels |
| `EVENTOS_SANDBOX_PAYMENTS` | `false` |
| `EVENTOS_PLATFORM_HOSTS`, `EVENTOS_CUSTOM_DOMAIN_TARGET` | Het eigen platformdomein en het CNAME-doel voor klantdomeinen (zie [WHITE-LABEL.md](../WHITE-LABEL.md)) |
| `EVENTOS_SNAPSHOT_SIGNING_KEY` | Uitvoer van `php artisan eventos:signing-key` |
| `EVENTOS_ADMIN_IP_ALLOWLIST` | Zelfde netwerken als `EVENTOS_ADMIN_ALLOW_CIDRS` |
| `EVENTOS_HEALTH_TOKEN`, `EVENTOS_TLS_ASK_TOKEN` | Willekeurig, ≥ 32 tekens |
| `EVENTOS_BACKUP_RECIPIENT` | De **publieke** age-sleutel |
| Alerting | `LOG_CHANNEL=stack`, `LOG_STACK=stderr,slack`, `LOG_SLACK_WEBHOOK_URL` |
| Push | `EVENTOS_PUSH_DRIVER=fcm`, `EVENTOS_FCM_PROJECT_ID` en `EVENTOS_FCM_CREDENTIALS` (pad naar het serviceaccount, alleen-lezen gemount) |

Bewaar een kopie van beide bestanden in de kluis. Zonder dezelfde `APP_KEY` is een restore onbruikbaar.

**Back-upsleutel.** Maak die op een **ander** toestel aan, niet op de server:

```bash
age-keygen -o eventos-backup-key.txt
```

De privésleutel gaat de kluis in. De regel `Public key: age1…` wordt `EVENTOS_BACKUP_RECIPIENT`.

**Images** (zolang er geen register is). Zet in `infra/compose/.env` `EVENTOS_REGISTRY=eventos` en `EVENTOS_VERSION=$(git rev-parse --short HEAD)`, en bouw dan:

```bash
V="$(git rev-parse --short HEAD)"
```

```bash
docker build -f infra/docker/backend.Dockerfile -t eventos/eventos-backend:$V . && docker build -f infra/docker/edge.Dockerfile -t eventos/eventos-edge:$V .
```

**Starten:**

```bash
C="docker compose -f infra/compose/docker-compose.prod.yml --env-file infra/compose/.env"
```

```bash
$C up -d mariadb redis && $C run --rm migrate
```

```bash
$C exec api php artisan eventos:launch:check
```

De laatste controle moet **0 blokkerende fouten** geven. Elk aandachtspunt (`let op`) krijgt een gedocumenteerde reden in de go-live-checklist.

```bash
$C up -d
```

**Eerste platformbeheerder:**

```bash
$C exec api php artisan eventos:platform-admin beheer@eventos.example
```

## 3. Cron op de host

Zie [OPERATIONS.md](../OPERATIONS.md) §3.4: een back-up elk uur en een maandelijkse restore-test.

```bash
sudo tee /etc/cron.d/eventos
```

Plak daarin de twee regels uit §3.4. Test de back-up meteen één keer met de hand:

```bash
sudo BACKUP_RECIPIENT=age1… /opt/eventos/infra/scripts/backup.sh
```

## 4. Controle na de uitrol (smoke test)

1. `curl -fsS https://<api-host>/api/v1/health` geeft `{"status":"ok"}`.
2. Het detailrapport met de header `X-Health-Token` geeft alles `ok`. Een heartbeat van een back-up of restore-test die nog nooit liep, staat op `fail` tot de eerste run.
3. Het Portal laadt met een geldig certificaat, en aanmelden werkt.
4. De admin-host geeft een 404 van buiten de allowlist en laadt vanaf de VPN.
5. Een niet-geverifieerd domein krijgt geen certificaat.
6. Een testopwaardering met de **live** provider voor € 1 op een testorganisatie, daarna een refund. Reconcilieer:

   ```bash
   $C exec api php artisan eventos:finance:reconcile --fail-on-discrepancies
   ```

7. De restore-test slaagt (verplicht vóór de eerste go-live):

   ```bash
   sudo BACKUP_IDENTITY=/pad/naar/sleutel.txt /opt/eventos/infra/scripts/restore-test.sh
   ```

## 5. Een nieuwe versie uitrollen

1. Lees de releasenotes. Zijn er migraties die tabellen herschrijven? Plan die dan buiten een evenement.
2. **Nooit tijdens een lopend evenement**, behalve voor een hotfix. Local Servers vangen een korte onderbreking op, maar online opwaarderen staat dan stil.
3. Maak een back-up:

   ```bash
   sudo BACKUP_RECIPIENT=age1… /opt/eventos/infra/scripts/backup.sh
   ```

4. Haal de nieuwe versie op (`git fetch && git checkout <tag>`), bouw de images zoals in §2 en zet `EVENTOS_VERSION=<nieuwe tag>` in `infra/compose/.env`. Met een register wordt dit `$C pull`.
5. Rol uit:

   ```bash
   $C run --rm migrate && $C up -d
   ```

6. Controleer met de launch-check, de health en de smoke test uit §4 (punten 1–4).
7. Noteer de uitrol: versie, tijd, wie.

**Terugdraaien.** Zet de vorige `EVENTOS_VERSION` terug en `up -d`. Migraties zijn voorwaarts-compatibel bedoeld. Kan een migratie niet terug, dan doe je een restore van de back-up uit stap 3. Dat gaat alleen na overleg, want transacties van na de back-up moeten dan opnieuw binnenkomen (Local Servers synchroniseren opnieuw).

## 6. Staging

Zelfde stappen met de overlay:

```bash
C="docker compose -f infra/compose/docker-compose.prod.yml -f infra/compose/docker-compose.staging.yml --env-file infra/compose/.env"
```

Op staging:

- `APP_ENV=staging`, sandbox-betalingen aan, Mailpit voor e-mail;
- **nooit productiedata**, ook niet geanonimiseerd zonder akkoord van de DPO;
- `EVENTOS_HEARTBEAT_RESTORE_TEST_MAX_MINUTES=0` als er daar geen restore-test draait.

Loadtests draaien alleen tegen staging ([PERFORMANCE.md](../PERFORMANCE.md) §3).

## 7. Mobiele apps

De bezoekersapp, de branded apps en de kassa-app volgen hun eigen releaseproces via de stores: zie [BRANDED-APPS.md](../BRANDED-APPS.md) en `apps/pos-app/README.md`. Zet bij een build voor productie `API_BASE_URL` (bezoekersapp) en `SNAPSHOT_PUBLIC_KEYS`. De publieke sleutel krijg je met `php artisan eventos:signing-key --show`.
