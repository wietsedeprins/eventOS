# EventOS – White-label

> Status: **Sprint 10** · Eigenaar: module `WhiteLabel` (domeinen, apps) en `Tenancy` (branding) · Module in het pakket: `white_label` (zie [`SAAS.md`](SAAS.md))

White-label laat een organisator EventOS tonen als zijn eigen product: in de portal, de bezoekersapp, e-mails en eventueel een eigen app in de stores ([`BRANDED-APPS.md`](BRANDED-APPS.md)). Basisregel: **alleen gestructureerde, gevalideerde waarden** (kleuren, lettertypes uit een vaste lijst, opnieuw gecodeerde afbeeldingen, platte tekst). Geen vrije HTML, CSS of scripts.

> **Tenantregel.** Een organisator kan nooit gegevens of branding van een andere organisator wijzigen. Branding, domeinen en apps hangen aan `organization_id`, worden opgezocht onder de tenant-scope en vallen onder `TenantIsolationTest`.

## 1. Lagen van branding

| Niveau | Waar ingesteld | Wat | Pakket |
|---|---|---|---|
| Organisatie | Portal → Branding | Weergavenaam, logo, primaire en accentkleur | Altijd |
| Organisatie | Portal → Branding | Lettertypes, welkomstscherm, app-icoon, e-mailbranding | `white_label` |
| Evenement | Evenement → App → Uitzicht | Kleuren, logo, lettertypes en welkomstscherm voor dat evenement | Kleuren/logo: `experience`; lettertypes/welkomst: `experience` + `white_label` |

Een evenement erft alles van de organisatie en overschrijft alleen wat het zelf instelt (`Presenter::branding`). Zo kan één organisator meerdere festivals elk in hun eigen stijl tonen.

Wie de branding mag wijzigen: `organization.manage` (organisatie) en `event.content.manage` (evenement). Staf zonder beheerrecht ziet de publieke branding, maar niet de e-mailinstellingen.

## 2. Afbeeldingen

| Afbeelding | Grootte | Verwerking |
|---|---|---|
| Logo | max. 512 px | Opnieuw gecodeerd naar PNG, metadata verwijderd |
| App-icoon | 1024×1024, vierkant | Vierkant verplicht, transparantie op wit gezet (de stores aanvaarden geen transparant icoon) |
| Welkomstafbeelding (organisatie of evenement) | max. 1600 px | Opnieuw gecodeerd |

Bestanden staan onder `tenants/{organization_uuid}/…` met een willekeurige naam; het vorige bestand wordt verwijderd. Ze zijn bewust publiek: ze verschijnen in apps en e-mails.

## 3. Typografie en welkomstscherm

**Lettertypes** komen uit een vaste lijst (`Shared\Branding\Typography`): `system`, `inter`, `roboto`, `open_sans`, `lato`, `montserrat`, `poppins`, `merriweather`, `playfair_display`. Er is een lettertype voor tekst en optioneel een voor titels.

- **Portal en web:** de lettertypes worden zelf gehost (`@fontsource`) en pas geladen als een organisatie ze gebruikt. Geen verzoeken naar externe fontdiensten.
- **Centrale app:** gebruikt altijd het systeemlettertype (geen tientallen MB aan fonts voor alle klanten).
- **Eigen app:** het lettertype wordt bij de build ingepakt (`BRAND_FONTS`); zonder fontbestanden valt de app terug op het systeemlettertype.

**Welkomstscherm:** titel (≤ 80 tekens) en tekst (≤ 500 tekens) per taal (`nl`, `en`, `fr`, `de`) en een afbeelding. De app toont het bij de eerste opening van een evenement.

## 4. Eigen domeinen

Een organisator kan tot **5 hostnames** koppelen (`organization_domains`), met doel `portal` (Organizer Portal) of `visitor_web` (publieke bezoekerspagina's).

**Verificatie (DNS)**

1. De organisator voegt `portal.festival.example` toe en krijgt een TXT-record: `_eventos-challenge.portal.festival.example` = `eventos-verify=<token>`, plus een CNAME naar `EVENTOS_CUSTOM_DOMAIN_TARGET`.
2. `POST domains/{domain}/verify` (max. 10/min) leest het TXT-record via `DnsResolver`. Gevonden → `verified`; anders `failed` met uitleg.
3. Een hostname kan door meerdere organisaties *geclaimd* worden, maar alleen wie het TXT-record bewijst krijgt hem (`verified_hostname` is een gegenereerde kolom met unieke index). Zo kan niemand een domein blokkeren door het als eerste in te voeren.

Geweigerd: IP-adressen, interne en gereserveerde TLD's (`.local`, `.internal`, `.test`, …) en de eigen hostnames van het platform met al hun subdomeinen (`EVENTOS_PLATFORM_HOSTS`).

**Gedrag op een klantdomein** (`BindCustomDomain`, globale middleware):

- De hostname wordt voor dat ene verzoek een Sanctum-stateful domein; de sessiecookie is host-only en wordt nooit met andere hosts gedeeld.
- Het verzoek is vastgezet op die organisatie: elke andere organisatie geeft **404**, `me/organizations` toont alleen die organisatie.
- Het Platform Admin is op een klantdomein **nooit** bereikbaar (404).
- `GET /public/app-config` geeft de publieke branding van het domein, zodat de portal er vóór het aanmelden al juist uitziet.

**TLS.** De reverse proxy (Caddy, on-demand TLS) vraagt via `GET /public/tls-allowed?domain=…&token=…` of een certificaat aangevraagd mag worden. Alleen geverifieerde domeinen met het juiste `EVENTOS_TLS_ASK_TOKEN` krijgen 200. **Zonder token weigert het endpoint alles**: er is geen open terugval waarmee iedereen certificaten zou kunnen laten aanvragen.

Een Platform Admin kan een domein uitschakelen (met reden, bv. misbruik) en later opnieuw vrijgeven; de organisator moet het dan opnieuw verifiëren. Gevonden domeinen worden 60 s gecachet en bij elke wijziging uit de cache gehaald.

## 5. E-mailbranding

E-mails aan teamleden en bezoekers (uitnodigingen, wachtwoordherstel, …) gebruiken het logo en de kleur van de organisatie. Met `white_label` ook:

- **afzendernaam** (de naam die ontvangers zien, bv. "Zomerfest" in plaats van de platformnaam);
- **reply-to** naar het adres van de organisator;
- **voettekst** (platte tekst, max. 500 tekens).

Het **afzenderadres blijft altijd dat van het platform**. EventOS verstuurt nooit uit naam van het domein van een klant (SPF, DKIM en DMARC blijven kloppen, geen spoofing). Eigen afzenderdomeinen met DKIM-verificatie zijn een latere uitbreiding.

## 6. API

**Organisator** onder `/organizations/{organization}`:

| Methode en pad | Wat | Recht · module |
|---|---|---|
| `GET`/`PATCH branding` | Kleuren, naam, lettertypes, welkomst, e-mailvelden | `organization.manage` · velden uit §3/§5: `white_label` |
| `POST`/`DELETE branding/logo` | Logo | `organization.manage` |
| `POST`/`DELETE branding/app-icon` · `branding/welcome-image` | App-icoon, welkomstafbeelding | `organization.manage` · `white_label` |
| `POST`/`DELETE events/{event}/experience/welcome-image` | Welkomstafbeelding van het evenement | `event.content.manage` · `experience` |
| `GET`/`POST domains` · `POST domains/{domain}/verify` · `DELETE domains/{domain}` | Eigen domeinen | `organization.manage` · `white_label` |

**Publiek:** `GET /public/app-config?host=`, `GET /public/apps/{key}/config`, `GET /public/tls-allowed`.

**Platform Admin:** `GET admin/domains`, `POST admin/domains/{id}/disable` (reden verplicht), `POST admin/domains/{id}/enable`.

**Foutcodes:** `module_not_in_plan` (403), `invalid_hostname` en `hostname_not_allowed` (422), `domain_exists` (422, al toegevoegd bij deze organisatie), `domain_limit_reached` (422), `domain_disabled` (422, uitgeschakeld door het platform). Een mislukte verificatie is geen fout: het domein krijgt status `failed` met de reden in `last_error` (TXT-record niet gevonden, of al geverifieerd door een andere organisatie).

## 7. Configuratie

| Variabele | Betekenis |
|---|---|
| `EVENTOS_PLATFORM_HOSTS` | Eigen hostnames van het platform (komma-gescheiden). Deze en hun subdomeinen kunnen nooit als klantdomein gekoppeld worden |
| `EVENTOS_CUSTOM_DOMAIN_TARGET` | CNAME-doel dat klanten instellen |
| `EVENTOS_TLS_ASK_TOKEN` | Gedeeld geheim met de reverse proxy voor on-demand TLS. Leeg = geen certificaten |
