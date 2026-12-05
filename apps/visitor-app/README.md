# EventOS – Visitor App

Native bezoekersapp voor **iOS en Android**, gebouwd met Flutter en Dart.

Bezoekers maken een account, kiezen een evenement (de app neemt dan de huisstijl van de organisator over), bekijken hun wallet en transacties, waarderen online op en tonen een persoonlijke, roterende QR-code. Eventinformatie en het laatst bekende saldo blijven offline beschikbaar.

## Functies (Sprint 3, opwaarderen bijgewerkt in Sprint 4)

| Domein | Wat |
|---|---|
| Authenticatie | Registreren, aanmelden, afmelden, wachtwoordherstel (mail met deep link `eventos://app/reset-password?...` of code), profiel (naam, taal), wachtwoord wijzigen, aangemelde toestellen bekijken en een verloren toestel afmelden |
| Evenementen | Lijst met zoeken, details met locatie en **bezoekersinformatie**, evenement kiezen, branding per evenement (kleuren en logo van de organisator) |
| Wallet | Beschikbaar saldo, **gereserveerd offline saldo**, transactiehistoriek, online opwaarderen: bedrag kiezen → betaalpagina van de provider in de browser (geen kaartgegevens in de app) → status opvolgen; het saldo verandert pas na bevestiging door de server |
| QR | Persoonlijke QR-code (geheim in secure storage), code vernieuwt elke 30 s lokaal, QR-code vernieuwen, verloren QR-code blokkeren |
| Offline | Events, walletsnapshot en historiek in SQLite; synchronisatiestatus bovenaan elk scherm; QR-code werkt offline |

## Architectuur

Feature-based, met per feature `data` / `domain` / `application` / `presentation`:

```
lib/
  main.dart, app.dart          opstart, thema (branding), router
  core/
    api/                       Dio-client, AuthInterceptor (token + refresh), ApiException (problem+json)
    config/                    --dart-define configuratie
    storage/                   SecureStore (Keychain/Keystore) · LocalDatabase (SQLite)
    sync/                      synchronisatiestatus
    router/                    GoRouter + auth-redirects
    theme/, format/            branding-thema, bedragen en datums
  features/
    auth/                      bezoekersaccount, tokens, profiel, toestellen
    events/                    publieke catalogus + offline cache, geselecteerd evenement
    wallet/                    wallets, ondertekende snapshots, historiek, opwaarderen
    qr/                        EOS1-codegenerator, QR-beheer
  shared/widgets/              gedeelde widgets (sync-banner, foutweergave)
```

| Keuze | Gebruik |
|---|---|
| **Riverpod** | State management (`Notifier`/`AsyncNotifier`, zonder codegeneratie) |
| **GoRouter** | Navigatie, deep links, redirects (catalogus publiek, wallet enkel aangemeld) |
| **Dio** | API-communicatie; `AuthInterceptor` voegt het access token toe, vernieuwt het proactief en bij 401, en deelt één refresh-call tussen gelijktijdige requests |
| **SQLite** (`sqflite`) | Eventinformatie, walletsnapshots, historiek, geselecteerd evenement |
| **Secure storage** (`flutter_secure_storage`) | Access/refresh tokens en QR-geheimen. Nooit in SQLite |

### Beveiliging en offline-regels

- **Geen lokale saldoaanpassingen.** Het saldo dat de app toont komt uitsluitend uit een door de server met **Ed25519 ondertekende snapshot**. De app verifieert de handtekening bij ontvangst én bij elke keer dat ze de opgeslagen snapshot leest. Een aangepaste rij in SQLite wordt verworpen en verwijderd; een snapshot van een andere wallet of een oudere versie vervangt nooit een nieuwere. Er bestaat geen code die een bedrag lokaal wijzigt: opwaarderen wordt alleen *voorbereid* (met `Idempotency-Key`), het saldo verandert pas als de server het zegt.
- **Sleutels.** De publieke sleutel komt van `GET /public/keys` (HTTPS) en wordt lokaal onthouden. Voor productie kan je ze vastpinnen in de build: `--dart-define=SNAPSHOT_PUBLIC_KEYS=<key_id>:<public_key>`.
- **Tokens.** Access token van 15 minuten, roterende refresh token per toestel. Weigert de server de refresh (bv. toestel op afstand afgemeld of hergebruik gedetecteerd), dan wist de app de sessie, de QR-geheimen en de lokale walletgegevens.
- **QR-code (EOS1).** `EOS1:{medium}:{stap}:{mac}`, HMAC-SHA256 over een stap van 30 s. Een screenshot is na ongeveer een minuut waardeloos. Wordt de code op een ander toestel geblokkeerd of vernieuwd, dan ruimt de app het lokale geheim op bij de volgende controle.
- **Afmelden** verwijdert tokens, QR-geheimen, wallets, historiek en het gekozen evenement van het toestel. Publieke eventinformatie blijft bewaard.

## Ontwikkelen

Vereist: Flutter 3.50 (Dart 3.14). Android: Android SDK 36 en Java 17. iOS: macOS met Xcode.

```bash
flutter pub get
flutter run --dart-define=API_BASE_URL=http://10.0.2.2:8000/api/v1   # Android-emulator → lokale backend
flutter run --dart-define=API_BASE_URL=http://localhost:8000/api/v1  # iOS-simulator
```

Start de backend lokaal met demodata (`php artisan eventos:demo` en `php artisan serve --host=0.0.0.0`) en meld je aan als `bezoeker@eventos.test` met wachtwoord `EventOS-demo-2027`.

| `--dart-define` | Betekenis |
|---|---|
| `API_BASE_URL` | Basis-URL van de API, inclusief `/api/v1` |
| `APP_VERSION` | Versie die als toestelinformatie wordt meegestuurd |
| `SNAPSHOT_PUBLIC_KEYS` | Optioneel: vastgepinde snapshot-sleutels `kid:key[,kid:key]` |

Debug-builds op Android mogen naar een `http://`-ontwikkelserver; release-builds alleen HTTPS. iOS staat enkel lokaal netwerkverkeer zonder TLS toe.

## Tests

```bash
flutter analyze
flutter test
```

| Testbestand | Dekt |
|---|---|
| `test/features/auth/auth_test.dart` | aanmelden, registreren, tokens in secure storage, refresh bij 401 en proactief, één gedeelde refresh, sessie-einde, offline sessie, afmelden (ook offline), wachtwoordherstel, router-guard |
| `test/features/auth/login_page_test.dart` | formuliervalidatie |
| `test/core/offline_storage_test.dart` | eventcache offline (lijst, detail, zoeken), opruimen van niet-publieke events, gekozen evenement, snapshot offline, gemanipuleerde/ongetekende/verwisselde snapshots, versiecontrole, historiek offline, opwaarderen zonder saldowijziging, wissen bij afmelden |
| `test/features/qr/qr_test.dart` | EOS1-testvectoren (gedeeld met de backend), rotatie per 30 s, geheim enkel in secure storage, vernieuwen, blokkeren (ook als de server al geblokkeerd heeft, en offline), onbekend formaat, opruimen bij blokkering op een ander toestel, roterende QR-widget |

De testvectoren in `test/fixtures` zijn kopieën van [`docs/test-vectors`](../../docs/test-vectors); de backend controleert dat ze identiek zijn.

## Builds

```bash
flutter build apk --release --dart-define=API_BASE_URL=https://api.example/api/v1
flutter build appbundle --release --dart-define=API_BASE_URL=https://api.example/api/v1
flutter build ios --release --no-codesign --dart-define=API_BASE_URL=https://api.example/api/v1   # op macOS
```

De workflow [`.github/workflows/visitor-app.yml`](../../.github/workflows/visitor-app.yml) draait format, analyse en tests, bouwt een release-APK op Linux en een (ongetekende) iOS-build op macOS. Ondertekening voor de stores (Android-keystore, Apple-certificaten) wordt toegevoegd zodra de store-accounts er zijn; release-builds gebruiken tot dan de debug-sleutel.

Bundle-ID / applicationId: `app.eventos.eventos_visitor`. White-label niveau 2 (eigen app per organisator via flavors) staat gepland, zie [MULTI-TENANCY.md](../../docs/MULTI-TENANCY.md#3-white-label).
