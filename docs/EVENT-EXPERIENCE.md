# EventOS – Event experience (Sprint 9)

De Visitor App toont per evenement het programma, de artiesten, favorieten, FAQ, praktische informatie, nieuws, contactgegevens en pushmeldingen. Organisatoren beheren alles in de Organizer Portal. Programma, FAQ en bezoekersinformatie blijven op het toestel beschikbaar zonder internet.

## 1. Overzicht

| Onderdeel | Waar |
|---|---|
| Backend | Module `Experience` (`apps/backend/src/Modules/Experience`) |
| Beheer | Organizer Portal → evenement → tabbladen **Programma**, **Info & FAQ**, **Nieuws & push**, **App** |
| Bezoekers | Visitor App → tabbladen **Programma**, **Nieuws**, **Wallet**, **Info**, **Profiel** |
| Rechten | `event.content.manage` (wijzigen; Event manager en organisatierollen met `events.manage_all`), `event.view` (bekijken) |

Een bezoeker heeft **geen account** nodig voor programma, nieuws en info. Zonder aanmelding volgt de app het gekozen evenement lokaal; een wallet wordt pas aangemaakt bij aanmelding.

## 2. Datamodel

| Tabel | Inhoud |
|---|---|
| `event_experiences` | Per evenement: talen (`locales`, `default_locale`), kleuren, logo, contact (e-mail, telefoon, noodnummer, website, adres, openingsuren, sociale media), `content_version` |
| `experience_stages` | Podia met kleur en volgorde |
| `experience_artists` | Artiesten: naam, bio (vertaald), genre, land, foto, links |
| `experience_performances` | Optredens: artiest, podium, start/einde (UTC), titel (vertaald), `cancelled`, `changed_at` |
| `experience_faq_items`, `experience_info_pages` | FAQ en praktische pagina's, vertaald, met volgorde en zichtbaarheid |
| `experience_news_posts` | Nieuws: vertaald, vastgepind, gepland publiceren |
| `push_devices`, `push_subscriptions`, `push_notifications` | Anonieme toestellen, abonnementen per evenement (nieuws, programmawijzigingen, favorieten), verzonden meldingen |

Alle tabellen dragen `organization_id` en vallen onder de tenant-scope ([MULTI-TENANCY.md](MULTI-TENANCY.md)). Alleen `push_devices` is tenantloos: een toestel kan evenementen van verschillende organisatoren volgen, maar ziet nooit gegevens van een andere bezoeker.

## 3. Meertaligheid en branding

- **Talen per evenement.** De organisator kiest 1 tot 4 talen uit `nl`, `en`, `fr`, `de` en een standaardtaal. Vertaalbare velden worden opgeslagen als JSON per taal. De standaardtaal is verplicht; talen die niet ingeschakeld zijn, worden geweigerd (422).
- **In de app.** De apptekst volgt de taal van het toestel (`nl`, `en`, `fr`; anders Nederlands). Inhoud toont de taal van het toestel als die vertaling bestaat, anders de standaardtaal van het evenement.
- **Branding.** Kleuren en logo van het evenement overschrijven die van de organisatie. De app kiest de tekstkleur op de merkkleur op basis van de luminantie.
- **Afbeeldingen** (logo, artiestenfoto's) worden door GD opnieuw gecodeerd. Metadata en eventuele ingesloten inhoud verdwijnen zo.

## 4. Offline: de inhoudsbundel

`GET /api/v1/public/events/{event}/content` geeft één bundel met branding, talen, contact, podia, artiesten, optredens, FAQ, info en gepubliceerd nieuws.

- **Versie.** Elke wijziging verhoogt `content_version` (`EventExperience::bump`). De `ETag` is daarop gebaseerd. De app stuurt `If-None-Match` en krijgt `304` als er niets veranderd is.
- **Tijd.** Optredens bevatten `starts_at`/`ends_at` (UTC) én `starts_local`/`ends_local` (wandkloktijd in de tijdzone van het evenement) en `day`. Een optreden vóór 06:00 hoort bij de festivaldag ervoor. De app heeft zo geen tijdzonedatabank nodig.
- **Verborgen inhoud** (ontwerpen, niet-zichtbare items, gepland nieuws) en evenementen in concept staan niet in de bundel. Een concept of onbekend evenement geeft `404`; de app wist dan haar lokale kopie.
- **App.** De bundel staat in SQLite (`event_content`, schema v2). De app synchroniseert bij opstarten, bij terugkeer naar de app, als de verbinding terugkomt, bij een pushmelding en elke 10 minuten. Zonder verbinding toont ze de bewaarde kopie met een offline-melding (live region voor schermlezers).
- **Favorieten** staan lokaal (`favorites`) en worden als "te synchroniseren" gemarkeerd. Zodra er verbinding is, stuurt de app ze mee met het pushabonnement.

## 5. Pushmeldingen

| Soort | Wie ontvangt | Hoe |
|---|---|---|
| Nieuws | Abonnees met `news` | Bij publiceren met **push** aangevinkt (één keer per bericht) |
| Programmawijziging | Bezoekers die het optreden als favoriet hebben, met `program_changes` | Automatisch als tijd, podium of annulering van een optreden verandert. Tekst in de taal van het toestel (nl/en/fr/de) |
| Losse melding | Alle abonnees | Organizer Portal → Nieuws & push |

- **Anoniem toestel.** `POST /public/push-devices` (platform, FCM-token, taal) geeft een `id` en een eenmalig `secret`. Het secret wordt gehasht opgeslagen (SHA-256), het token versleuteld. Elke volgende call stuurt `X-Device-Secret`; een fout secret of onbekend toestel geeft `404`. Bij herinstallatie verhuist een token naar het nieuwe toestel.
- **Abonnement.** `PUT /public/push-devices/{id}/subscriptions/{event}` met `news`, `program_changes`, `favorites` (max. 500 optredens van dat evenement). `DELETE` stopt met volgen.
- **Limiet.** Maximaal `EVENTOS_PUSH_MAX_PER_HOUR` meldingen (standaard 10) per evenement per uur; daarboven `429 push_limit_reached`. Een programmawijziging wordt altijd opgeslagen; een geweigerde push komt terug als `push_error`.
- **Verzending** gebeurt in een job na de commit. Ongeldige tokens (FCM `UNREGISTERED`/`INVALID_ARGUMENT`) worden uitgeschakeld.
- **Driver.** `EVENTOS_PUSH_DRIVER=log` (standaard: alleen loggen) of `fcm` met `EVENTOS_FCM_PROJECT_ID` en `EVENTOS_FCM_CREDENTIALS` (pad naar het service-account-JSON, nooit in de repository). In de app staat push alleen aan met de `FIREBASE_*` dart-defines ([apps/visitor-app/README.md](../apps/visitor-app/README.md)).

## 6. Beveiliging

- Beheer-endpoints vallen onder de organisatie-scope en `EventPolicy::manageContent`. Een gebruiker van een andere organisatie krijgt `404` (getest in `ExperienceTest` en `TenantIsolationTest`).
- Publieke endpoints hebben rate limits: `event-content` (120/min per IP) en `push-register` (20/min).
- Een toestel kan alleen favorieten van optredens uit het gevolgde evenement opslaan.
- Een pushmelding bevat alleen titel, tekst en evenement-/item-id; geen persoonsgegevens.

## 7. Toegankelijkheid (app)

- Favorietknoppen van 48×48 met een label ("De Nachtegalen 21:00 toevoegen aan favorieten") en een eigen schermlezeractie naast "artiest openen".
- Koppen gemarkeerd als heading, optredens als één samengevoegde beschrijving (artiest, podium, tijd, status).
- Status (nu bezig, gewijzigd, geannuleerd) altijd met tekst, nooit alleen met kleur; geannuleerd ook doorstreept.
- Widgettests controleren de Android- en iOS-tikdoelrichtlijnen, gelabelde tikdoelen, tekstcontrast en 200 % tekstgrootte.

## 8. Endpoints

Zie [API.md §2.4](API.md#24-event-experience-sprint-9).
