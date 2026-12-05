# Compose

| Bestand | Gebruik |
|---|---|
| `docker-compose.dev.yml` | Lokale ontwikkeling (backend, MariaDB, Redis, Mailpit) |
| `docker-compose.prod.yml` | Productie: edge (Caddy), api, worker, scheduler, migrate, MariaDB, Redis. Read-only containers, niet-root, intern datanetwerk |
| `docker-compose.staging.yml` | Overlay op prod voor staging: één worker, kleinere MariaDB, Mailpit |
| `prod.env.example` · `staging.env.example` | Compose-instellingen (kopiëren naar `.env`, `chmod 600`) |

Stap voor stap: [docs/manuals/DEPLOYMENT.md](../../docs/manuals/DEPLOYMENT.md). Achtergrond: [docs/OPERATIONS.md](../../docs/OPERATIONS.md). Een productie-uitrol gebeurt nooit automatisch: zie [docs/GO-LIVE.md](../../docs/GO-LIVE.md).
