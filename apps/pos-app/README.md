# EventOS Kassa (POS-app)

Flutter · Dart · iOS en Android. Native kassa die **altijd via de EventOS Local Server** verkoopt: online en tijdens een internetstoring binnen het offline budget van elke wallet ([docs/OFFLINE-PROTOCOL.md](../../docs/OFFLINE-PROTOCOL.md), [ADR-0007](../../docs/adr/0007-offline-payments-only-against-reserved-allocations.md), [ADR-0008](../../docs/adr/0008-pos-staff-sign-in-at-the-local-server.md)). Het protocol zelf (ondertekening, outbox, toestelketen) zit in [`packages/dart-offline`](../../packages/dart-offline) (`PosClient`).

## Flow

```
eenmalig (beheerder, online)            elke dienst (medewerker)            elke verkoop
──────────────────────────────          ─────────────────────────           ─────────────────────────────
cloudlogin → evenement → verkooppunt    naam kiezen → kassa-PIN             categorie → producten tikken
→ terminal → adres Local Server         (Local Server controleert,          → Afrekenen → QR scannen
→ toestel registreren (mTLS-cert)        ook offline)                       → BETAALD / NIET BETAALD
→ cloudtoken ingetrokken                                                    (kleur, geluid, trilling)
```

| Scherm | Inhoud |
|---|---|
| Toestel instellen | Medewerkerslogin van de beheerder, **evenementselectie**, **verkooppuntselectie**, terminal, adres van de Local Server |
| Aanmelden | Alleen medewerkers met rechten op deze terminal; groot PIN-klavier |
| Verkopen | **Terminalidentificatie** (verkooppunt · terminal) en kassier in de balk, **productcategorieën** (chips), **productoverzicht** (grote tegels: tik = +1, lang drukken = −1), **winkelmandje** met **aankoopbedrag** en één knop *Afrekenen* |
| Afrekenen | Te betalen bedrag, **QR-scanner** (camera), verwerking, **betalingsbevestiging** over het hele scherm met geluid en trilling. Na *Betaald* start na 3 s de volgende klant. |
| Transactiehistoriek | Lokaal (ook offline), met per betaling de sync-status: *in de cloud* of *wacht op sync* |
| Vergrendeld | Na 2 min inactiviteit of zodra de app naar de achtergrond gaat; PIN van de kassier of *Andere medewerker* |
| Onderbroken betaling | Na een crash midden in een betaling: *opnieuw versturen* (zelfde transactie, nooit dubbel) of *klant is weg* (alleen navragen) |
| Toestel | Evenement, verkooppunt, terminal, toestel-id, Local Server, verbinding; toestel opnieuw instellen |

De **statusbalk** staat op elk scherm: *Online* (groen), *Offline modus — betalen kan binnen het offline budget* (oranje), *Te lang offline* of *Geen verbinding met de Local Server — betalen kan nu niet* (rood), plus het aantal betalingen van dit toestel dat nog niet in de cloud is.

## Offline en herstel

- **Lokale productcatalogus**: de catalogus van de terminal komt uit de getekende configuratie van de Local Server en wordt op het toestel bewaard (`catalog.json`).
- **Lokale API-verbinding**: HTTPS met mTLS naar de Local Server op het LAN; de app vertrouwt alleen de site-CA.
- **Lokale verkoopregistratie**: elk verzoek staat in de SQLite-outbox vóór het verstuurd wordt; alleen een geverifieerde, ondertekende autorisatie telt als betaald. Zonder Local Server is er **geen fallback**.
- **Synchronisatiestatus**: `GET /v1/device/state` en `/v1/device/transactions` (elke 5 s en bij openen van de historiek).
- **Herstel na app-crash**: outbox, toestelketen, aangemelde kassier en winkelmandje (`cart.json`) staan op schijf; een betaling zonder antwoord opent bij de start het herstelscherm.

## Beveiliging

- **Geregistreerde toestellen**: P-256-sleutel per toestel, clientcertificaat van de site-CA, intrekbaar door de organisator.
- **Veilige tokenopslag**: de privésleutel staat in Android Keystore / iOS Keychain (`flutter_secure_storage`, `first_unlock_this_device`), niet in de database. De kassa bewaart **geen** cloudtoken: dat van de beheerder wordt na de registratie ingetrokken. Back-up en apparaatoverdracht zijn uitgeschakeld (`data_extraction_rules.xml`, `allowBackup=false`).
- **Medewerkerstoegang en rechten per verkooppunt**: kassa-PIN, gecontroleerd door de Local Server tegen de getekende configuratie (dezelfde POS-rechten als online). Elke betaling draagt de kassier.
- **App-vergrendeling**: inactiviteit en achtergrond.
- **Logs**: `PosLog` redigeert alles (ook Flutter-fouten): geen QR-codes, wallet-id's, bedragen, PIN's, tokens of sleutels. In release-builds gaat niets naar de console.

## Ontwikkelen

```bash
flutter pub get
flutter run --dart-define=EVENTOS_API=https://api.eventos.example/api/v1/   # prefill van het setup-scherm
dart format lib test integration_test && flutter analyze && flutter test      # unit- en widgettests
```

## Integratietests (QR-scanning, verkoop, offline transacties)

Ze draaien tegen de **echte** backend en Local Server. Start eerst de testomgeving (vereist MariaDB, PHP 8.4, Dart):

```bash
cd ../local-server && dart run tool/pos_test_env.dart --backend ../backend --database eventos_pos_test   # wacht op READY
```

Daarna, in `apps/pos-app`:

```bash
flutter test integration_test -d flutter-tester                                            # op de host (Linux/macOS)
flutter test integration_test -d emulator-5554 --dart-define=POS_TEST_HOST=10.0.2.2        # Android-emulator
flutter test integration_test -d <simulator-udid> --dart-define=POS_TEST_IOS_SIMULATOR=true  # iOS-simulator
```

| Suite | Wat |
|---|---|
| `qr_scanning_test.dart` | Toestel instellen via de UI (fout wachtwoord, evenement, verkooppunt, terminal); codes die geen EventOS-QR zijn (geweigerd op het toestel, niets verstuurd); vervalste en verlopen QR (Local Server weigert); geldige QR betaalt; op Android/iOS: de echte camera-decoder (ML Kit / Vision) leest een gerenderde QR-afbeelding |
| `sale_test.dart` | Kassier-aanmelding, terminalidentificatie, categorieën, mandje, bedrag, betaald met geluid, historiek tot *in de cloud*; onvoldoende saldo; mandje overleeft een crash; vergrendeling met foute en juiste PIN; crash midden in een betaling → herstel, exact één keer aangerekend |
| `offline_test.dart` | Internet weg: offline modus, verkopen binnen het budget, *2 niet gesynchroniseerd*, na herstel alles in de cloud; aanmelden met PIN zonder internet; Local Server weg: duidelijke melding, afrekenen onmogelijk, niets aangerekend; elke offline transactie exact één keer in de cloud |

In CI ([`.github/workflows/pos-app.yml`](../../.github/workflows/pos-app.yml)) draaien ze op de host, op een Android-emulator (API 34, tablet) en op een iOS-simulator (iPad), naast de release-builds voor beide platformen.

Op de iOS-simulator draait CI ze via [`tool/ios_integration_test.sh`](tool/ios_integration_test.sh) `<simulator-udid> <logmap>`: één `flutter test` per bestand, onder een waakhond. `flutter test` vindt de VM Service van de app op een simulator via `simctl … log stream`. Als de app die regel logt voordat die stream luistert, wacht `flutter test` eindeloos, zonder uitvoer en zonder timeout. De waakhond stopt zo'n run na 6 minuten stilte na de Xcode-build, toont diagnose (draait de app, staat de VM Service-regel in het simulatorlog) en start het bestand opnieuw, hoogstens 3 keer. Testfouten worden nooit herhaald; elke test heeft een timeout van 3 minuten (`posTestTimeout`).
