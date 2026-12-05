# EventOS – Centrale app en eigen (branded) apps

> Status: **Sprint 10** · Beslissing: [ADR-0011](adr/0011-branded-apps-from-one-codebase.md) · Module in het pakket: `branded_app` (zie [`SAAS.md`](SAAS.md))

EventOS heeft **één bezoekersapp-codebase** (`apps/visitor-app`). Daaruit komen twee soorten apps:

| | Centrale EventOS-app | Eigen app van een klant |
|---|---|---|
| In de stores als | "EventOS", uitgegeven door EventOS | "Zomerfest", met eigen naam en icoon |
| Evenementen | Alle publieke evenementen van alle organisaties | Alleen die van één organisatie, of één vast evenement |
| Branding | EventOS tot de bezoeker een evenement kiest, daarna die van het evenement | Altijd die van de klant, ook vóór de eerste synchronisatie en offline |
| Configuratie | Geen brand-defines | `--dart-define-from-file=brand/dart_defines.json` |
| Uitschakelen | n.v.t. | Platform Admin zet de app op *opgeschort*; de app toont dan een melding |

Er is **geen fork per klant**: elke verbetering aan de app gaat naar alle eigen apps bij hun volgende build.

## 1. Hoe de app weet wat ze is

Build-time defines (`lib/core/config/app_config.dart`):

| Define | Betekenis |
|---|---|
| `BRAND_KEY` | Sleutel van de app (leeg = centrale app) |
| `BRAND_ORGANIZATION` | Organisatie waarop de app vastzit |
| `BRAND_EVENT` | Optioneel: het enige evenement van de app |
| `BRAND_APP_NAME`, `BRAND_PRIMARY`, `BRAND_ACCENT` | Naam en kleuren vóór de eerste synchronisatie |
| `BRAND_FONTS` | Ingepakte lettertypes |
| `API_BASE_URL` | API van het platform |

Bij het opstarten haalt een eigen app `GET /public/apps/{key}/config` op (publiek, gecachet 5 min) en bewaart het antwoord in SQLite voor offline gebruik. Het antwoord bevat de huidige branding, de vergrendeling (organisatie, evenement) en `available`. Zo kunnen kleuren, logo en welkomstscherm wijzigen **zonder nieuwe store-release**, en kan het platform een app uitschakelen.

**Gedrag in de app**

- **Vergrendeld op een organisatie:** de evenementenlijst vraagt `GET /public/events?organization={id}`; de server filtert. Andere organisaties zijn niet zichtbaar.
- **Vergrendeld op een evenement:** er is geen catalogus. De app selecteert het evenement zelf en `/events` leidt naar dat evenement.
- **Opgeschort:** de app toont *Deze app is tijdelijk niet beschikbaar.* **Uit roulatie** (404): *Deze app is niet langer beschikbaar.* Wallets en saldo blijven op de server bestaan: uitschakelen van een app raakt geen geld.
- **Offline zonder cache:** de build-configuratie wordt gebruikt.

**Deep links.** Een eigen app registreert naast `eventos://` ook `eventos-<key>://`. Mails van het platform blijven `eventos://app/…` gebruiken; als beide apps geïnstalleerd zijn kiest het besturingssysteem. Mails met het schema van de eigen app volgen later.

## 2. Levenscyclus

```mermaid
stateDiagram-v2
    [*] --> draft: organisator maakt aan
    draft --> requested: organisator vraagt aan (icoon verplicht)
    requested --> in_progress: EventOS start de productie
    requested --> draft: teruggestuurd (reden)
    in_progress --> in_review: ingediend bij de stores
    in_review --> live: goedgekeurd
    in_review --> in_progress: afgewezen, nieuwe build
    live --> in_progress: nieuwe versie
    live --> suspended: opgeschort (reden)
    in_progress --> suspended
    in_review --> suspended
    suspended --> live
    suspended --> in_progress
    draft --> retired
    requested --> retired
    in_progress --> retired
    in_review --> retired
    live --> retired
    suspended --> retired
    retired --> [*]
```

- **Organisator** (Portal → Eigen app): naam (≤ 30 tekens, de limiet van de stores), naam in de store, uitgever (`eventos` of `organization`: wiens store-account), vergrendeling op de hele organisatie of één evenement, icoon en splash-kleur. Alleen in `draft` te wijzigen; daarna verloopt alles via EventOS.
- **EventOS** (Platform Admin → Eigen apps): bundle-id en application-id (globaal uniek), statusovergangen (reden verplicht bij teruggestuurd, opgeschort en uit roulatie), manifest downloaden en releases registreren.
- De sleutel wordt door de server gemaakt uit de naam (`[a-z][a-z0-9]{1,39}`), is globaal uniek en verandert nooit.
- De runtime-configuratie wordt geserveerd in `in_progress`, `in_review`, `live` en `suspended`; in `draft`, `requested` en `retired` geeft ze 404.

## 3. Build-manifest

`GET admin/apps/{id}/manifest` geeft het **build-manifest**: alles wat een build nodig heeft, uit dezelfde bron als de runtime-configuratie, zodat build en live app nooit verschillen. Het bevat alleen publieke gegevens: geen signeersleutels, geen store-credentials.

```json
{
  "format": 1,
  "key": "zomerfest",
  "app_name": "Zomerfest",
  "store_name": "Zomerfest 2027",
  "publisher": "organization",
  "ios": { "bundle_id": "be.zomerfest.app", "next_build_number": 4 },
  "android": { "application_id": "be.zomerfest.app", "next_build_number": 4 },
  "icon_url": "https://…/app-icon-….png",
  "splash_color": "#0F766E",
  "lock": { "organization": { "id": "…", "name": "Zomerfest vzw" }, "event": null },
  "branding": { "primary_color": "#0F766E", "typography": { "font_family": "montserrat" } },
  "api_base_url": "https://api.eventos.example/api/v1",
  "deep_link_scheme": "eventos-zomerfest"
}
```

Het manifest wordt bewaard als `apps/visitor-app/brands/<key>/manifest.json`. De git-historiek is zo ook de historiek van wat er per merk gebouwd is, en een wijziging gaat door code review.

## 4. Een merk toepassen

```bash
dart run tools/apply_brand.dart brands/<key>/manifest.json --fonts-dir brands/<key>/fonts
```

`tools/apply_brand.dart` valideert het manifest (formaat, sleutel, bundle-id's, kleuren, https) en past de werkkopie aan voor één build:

| Wat | Waar |
|---|---|
| Brand-defines | `brand/dart_defines.json` |
| Icoon en config voor `flutter_launcher_icons` | `brand/icon.png`, `brand/launcher_icons.yaml` |
| Android application-id en label | `android/app/build.gradle.kts`, `AndroidManifest.xml` |
| iOS bundle-id en weergavenaam | `project.pbxproj` (alleen het app-target), `Info.plist` |
| Deep-link-schema `eventos-<key>` | `AndroidManifest.xml`, `Info.plist` |
| Lettertypes (als `<Family>-Regular.ttf` aanwezig is) | `brand/fonts/`, `pubspec.yaml` |

`--check` valideert alleen. `brand/` staat in `.gitignore`; CI draait het script op een verse checkout per merk. Lettertypebestanden (OFL) worden per merk in `brands/<key>/fonts/` gezet; zonder bestanden gebruikt de app het systeemlettertype.

## 5. Releaseproces

```mermaid
flowchart LR
    A[Organisator vraagt aan] --> B[EventOS: ids instellen, status in_progress]
    B --> C[Manifest naar brands/key/ via PR]
    C --> D[workflow branded-apps: build per merk]
    D --> E[Release registreren in Platform Admin]
    E --> F[Upload naar TestFlight / interne test]
    F --> G[Store-review, status in_review]
    G --> H[live]
```

**Workflow `.github/workflows/branded-apps.yml`**

- Bij elke push en pull request: alle manifesten valideren en het voorbeeldmerk voor Android bouwen. Zo breekt een wijziging aan de app nooit stilletjes de eigen apps.
- `workflow_dispatch` met `brand` (één sleutel of `all`) en `platforms`: bouwt elk merk in een eigen matrix-job (`fail-fast: false`, één kapot merk houdt de andere niet tegen). Het buildnummer komt uit het manifest.
- Een nieuwe versie van de centrale app wordt naar alle eigen apps gebracht met `brand: all`.

**Signeren en uploaden.** Per merk een eigen GitHub-environment (`brand-<key>`) met de geheimen van het store-account van de uitgever: keystore voor Android en certificaat plus provisioning profile of App Store Connect API-sleutel voor iOS. Een environment kan een verplichte goedkeuring hebben. De signeer- en uploadstappen worden toegevoegd zodra het eerste store-account gekoppeld is; tot dan levert de workflow **ongesigneerde artefacten** en publiceert ze niets. Er wordt nooit automatisch naar productie gepubliceerd.

**Releaseregister.** Elke build wordt geregistreerd (`POST admin/apps/{id}/releases`): platform, versie, buildnummer, track (`internal`, `beta`, `production`), status (`queued` → `building` → `submitted` → `released`, of `failed`/`rejected`), commit en CI-link. Het buildnummer moet per platform stijgen (409 `build_number_not_increasing`); een release kan pas vanaf `in_progress`.

**Schaal.** Kosten per merk zijn één matrix-job per platform per release. Honderden merken vragen geen codewijziging: alleen manifesten. Wat per merk handwerk blijft is het store-account en de review door Apple en Google; daarom start de productie pas na een aanvraag en een bevestiging door EventOS.

## 6. Tenantgrenzen

- De organisator ziet en wijzigt alleen apps van de eigen organisatie (`{brandedApp}` wordt onder de tenant-scope opgezocht); een evenement uit een andere organisatie geeft 422 `event_not_found`.
- Bundle-id's, application-id's en sleutels zijn globaal uniek: een klant kan geen app van een andere klant overnemen.
- De publieke configuratie bevat alleen publieke branding en de vergrendeling, nooit e-mailinstellingen, leden of andere gegevens.
- Een vergrendelde app vraagt alleen evenementen van zijn organisatie op; de server filtert, de app vertrouwt niet op zichzelf.
