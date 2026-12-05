# Docker

| Image | Dockerfile | Inhoud |
|---|---|---|
| `eventos-backend` | `backend.Dockerfile` | PHP 8.4-FPM met de Laravel-backend, draait als `www-data`. Eén image voor `api`, `worker`, `scheduler` en `migrate` (ander commando per dienst) |
| `eventos-edge` | `edge.Dockerfile` | Caddy 2.10 met de gebouwde Organizer Portal en Platform Admin en `infra/caddy/Caddyfile` |

CI bouwt beide images en controleert dat de backend niet als root draait (`.github/workflows/operations.yml`). Gebruik in productie altijd een onveranderlijke tag (`EVENTOS_VERSION`). Zie [docs/OPERATIONS.md](../../docs/OPERATIONS.md) §1.
