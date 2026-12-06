# Installatiehandleiding

Voor ontwikkelaars en testers die EventOS lokaal of in een testomgeving willen draaien. Staging en productie installeer je met de [handleiding deployment](DEPLOYMENT.md). Wil je EventOS vooral tonen? Volg dan de [demohandleiding](DEMO.md): stap voor stap, met demodata en een draaiboek.

## 1. Vereisten

| Onderdeel | Versie | Nodig voor |
|---|---|---|
| PHP met Composer | 8.4 (extensies: `pdo_mysql`, `intl`, `bcmath`, `zip`, `pcntl`, `redis`, `sodium`) | Backend |
| MariaDB | 11.4 aanbevolen (10.11+) | Backend, tests |
| Redis | 7 (optioneel lokaal) | Queue en cache zoals in productie |
| Node.js met pnpm | Node 22+, pnpm 10 | Organizer Portal, Platform Admin, e2e |
| Flutter | stabiele versie uit `apps/visitor-app/pubspec.yaml` | Bezoekersapp, kassa-app |
| Dart | meegeleverd met Flutter | Local Server, offline packages |
| Docker | 24+ met Compose v2 | Alternatief voor alles hierboven; loadtests (k6) |

## 2. Backend

```bash
cd apps/backend && cp .env.example .env
```

Vul in `.env` de databasegegevens in (`DB_DATABASE=eventos`, `DB_USERNAME`, `DB_PASSWORD`). Daarna:

```bash
composer install
```

```bash
php artisan key:generate
```

```bash
php artisan eventos:signing-key
```

Het laatste commando toont een nieuwe sleutel voor offline betalingen. Zet de waarde in `EVENTOS_SNAPSHOT_SIGNING_KEY`.

```bash
php artisan migrate --seed && php artisan storage:link
```

```bash
php artisan eventos:demo && php artisan serve
```

De API draait op `http://localhost:8000/api/v1`. Controleer met `curl http://localhost:8000/api/v1/health`.

**Alles via Docker** (vanuit de repository-root):

```bash
docker compose -f infra/compose/docker-compose.dev.yml up -d --build
```

```bash
docker compose -f infra/compose/docker-compose.dev.yml exec backend php artisan migrate --seed
```

De API draait dan op `http://localhost:8080/api/v1`, Mailpit op `http://localhost:8025`.

## 3. Organizer Portal en Platform Admin

```bash
pnpm install
```

```bash
pnpm dev:portal
```

```bash
pnpm dev:admin
```

| App | URL | Demo-account (wachtwoord `EventOS-demo-2027`) |
|---|---|---|
| Organizer Portal | http://localhost:5173 | `beheerder@zomerklanken.test` |
| Platform Admin | http://localhost:5174 | `admin@eventos.test` |

## 4. Apps

```bash
cd apps/visitor-app && flutter run --dart-define=API_BASE_URL=http://10.0.2.2:8000/api/v1
```

`10.0.2.2` is het adres van je computer vanuit de Android-emulator. Demobezoeker: `bezoeker@eventos.test`.

De kassa-app en de Local Server: zie de [kassahandleiding](POS.md) en de [handleiding Local Server](LOCAL-SERVER.md).

## 5. Tests

| Wat | Commando |
|---|---|
| Backend (echte MariaDB) | `cd apps/backend && php artisan test` |
| Concurrency (echte parallelle processen) | `cd apps/backend && CONCURRENCY_TESTS_REQUIRED=1 php artisan test tests/Concurrency` |
| Frontend unit, typecheck | `pnpm test`, `pnpm typecheck` |
| End-to-end (Playwright) | `pnpm e2e` |
| Apps | `flutter analyze && flutter test` in `apps/visitor-app` en `apps/pos-app` |
| Local Server en protocol | `dart test` in `packages/dart-offline` en `apps/local-server` |
| Loadtest cloud-API | `infra/load/run-local.sh 64 60s` (vereist Docker) |
| Loadtest Local Server | `cd apps/local-server && dart run tool/load_offline.dart --backend ../backend --database eventos_sim` |

## 6. Problemen

| Symptoom | Oplossing |
|---|---|
| `SQLSTATE[HY000] [1045]` | Klopt de databasegebruiker in `.env`? Bestaat de database (`CREATE DATABASE eventos`)? |
| Portal geeft 419 of meldt "sessie verlopen" | `SANCTUM_STATEFUL_DOMAINS` moet `localhost:5173,localhost:5174` bevatten, en `SESSION_DOMAIN` moet leeg zijn |
| Afbeeldingen laden niet | `php artisan storage:link` |
| Fout `EVENTOS_SNAPSHOT_SIGNING_KEY is not configured` | De signeersleutel voor offline betalingen ontbreekt (zie §2) |
