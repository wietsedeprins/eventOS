# Scripts

Operationele scripts voor de productiestack ([docs/OPERATIONS.md](../../docs/OPERATIONS.md) §4–5). Ze draaien op de Docker-host via cron, niet in de containers.

| Script | Doel |
|---|---|
| `backup.sh` | Consistente dump (`--single-transaction`) + publieke bestanden, versleuteld met age, SHA-256, optioneel off-site via rclone, lokale retentie, heartbeat `backup` |
| `restore.sh <bestand> <db> [--replace]` | Terugzetten na controle van de checksum. Overschrijft alleen met `--replace` |
| `restore-test.sh [bestand]` | Maandelijks: nieuwste back-up in een scratch-database, controle van schema, triggers en reconciliatie, opruimen, heartbeat `restore_test` |
| `lib.sh` | Gedeelde instellingen (`COMPOSE`, `DB_EXEC`, `APP_EXEC`, `BACKUP_DIR`) |

Vereist op de host: `age`, `gzip`, `sha256sum` en optioneel `rclone`. De privésleutel (`BACKUP_IDENTITY`) staat nooit op de productiehost, behalve na een gedocumenteerde risicoafweging. CI test back-up en restore tegen een echte MariaDB (`.github/workflows/operations.yml`).
