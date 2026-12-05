# EventOS Local Server

Dart · SQLite · HTTPS met mTLS. De Local Server is de edge-server op de eventlocatie. Hij autoriseert walletbetalingen van de POS-toestellen in het LAN, ook als de internetverbinding wegvalt, maar **uitsluitend tegen offline budgetten die de cloud vooraf reserveerde** (allocaties). Protocol: [docs/OFFLINE-PROTOCOL.md](../../docs/OFFLINE-PROTOCOL.md). Beslissing: [ADR-0007](../../docs/adr/0007-offline-payments-only-against-reserved-allocations.md).

## Gebruik

```bash
dart pub get
dart compile exe bin/local_server.dart -o eventos-local-server

# 1. Registreren met de eenmalige code uit het Organizer Portal (Edge → Local Servers)
./eventos-local-server --data /var/lib/eventos enroll --cloud https://api.eventos.example/api/v1/ \
    --code ABCD-EFGH-JKLM-NPQR --hostname 192.168.10.2

# 2. Starten op het LAN-adres (een publiek adres wordt geweigerd)
./eventos-local-server --data /var/lib/eventos serve --bind 192.168.10.2 --port 8443

# Status en reconciliatie met de cloud
./eventos-local-server --data /var/lib/eventos status
./eventos-local-server --data /var/lib/eventos reconcile
```

## Lokale API (alleen voor POS-toestellen met een clientcertificaat van de site-CA)

| Endpoint | Doel |
|---|---|
| `GET /v1/health` | Modus: `online`, `offline` (geen cloud, autoriseert nog) of `locked` (te lang offline) |
| `POST /v1/enroll` | Toestelregistratie: code + CSR, doorgegeven aan de cloud (de enige route zonder clientcertificaat) |
| `GET /v1/catalog` | Catalogus van de terminal van het toestel, uit de getekende configuratie |
| `GET /v1/device/state` | Toestelketen (`seq`, `prev`) na een herstart |
| `POST /v1/payments` | Betaling autoriseren (§6 van het protocol) |
| `GET /v1/payments/{tx}` | Bestaande autorisatie opvragen. Wordt gebruikt om een onbesliste betaling af te breken, en autoriseert nooit opnieuw. |

## Structuur

| Bestand | Inhoud |
|---|---|
| `lib/src/store.dart` | SQLite-schema (WAL, `synchronous=FULL`), `BEGIN IMMEDIATE`-transacties |
| `lib/src/authorizer.dart` | Alle autorisatieregels, hash-chain, handtekening, audit log |
| `lib/src/sync.dart` | Push van batches, heartbeat, configuratie, allocaties, afrekenen, reconciliatie |
| `lib/src/api.dart` | HTTPS-server met mTLS en controle op het privé-adres |
| `tool/simulate.dart` | Geautomatiseerde storingssimulaties (zie hieronder) |

## Tests en simulaties

```bash
dart analyze && dart test
```

De simulaties draaien tegen de **echte** stack:
- de Laravel-backend op een eigen database;
- deze Local Server als apart, gecompileerd proces;
- drie POS-clients uit `packages/dart-offline`;
- TCP-proxies die internet en LAN onderbreken, of een verzoek doorlaten maar het antwoord laten wegvallen;
- SIGKILL om een stroomonderbreking na te bootsen.

```bash
# vereist: MariaDB met een lege database waartoe de backend-.env toegang heeft, PHP 8.4, Dart 3
dart run tool/simulate.dart --backend ../backend --database eventos_sim            # alle 12 scenario's (~2 min)
dart run tool/simulate.dart --backend ../backend --database eventos_sim --quick    # zonder de tijdslimiettest
```

Het rapport komt in `build/simulation-report.md`. Een voorbeeld staat in [docs/simulations/offline-simulation-report.md](../../docs/simulations/offline-simulation-report.md). De exitcode is 0 alleen als elk scenario slaagt.
