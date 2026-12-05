# EventOS – Multi-tenant architectuur

> Status: **Voorstel Sprint 0** · Eigenaar: module `Tenancy` (M2) + Shared Kernel `TenantContext`

> **Sprint 1:** gebouwd met `organizations` als tenant en `organization_id` als tenant-kolom. Implementatie: `apps/backend/src/Shared/Tenancy` en `apps/backend/src/Modules/Tenancy`. De lagen 1–6 en 9 uit §2.1 zijn geïmplementeerd en getest; 7 (cache-prefix) en 8 (bestandsopslag) volgen zodra cache/bestanden tenant-data bevatten; 10 (statische analyse) staat nog open.

> **Sprint 2:** laag 8 (bestandsopslag) is in gebruik voor organisatielogo's: `tenants/{organization_uuid}/branding/logo-{random}.png`. Logo's zijn bewust publiek (ze verschijnen in de bezoekersapp), worden server-side opnieuw gecodeerd naar PNG (max. 512 px, geen metadata of ingesloten code) en het vorige bestand wordt verwijderd. Private tenant-bestanden volgen later met signed URLs. White-label **niveau portaal** is gebouwd: `organization_brandings` (weergavenaam, primaire en accentkleur, logo) en het Organizer Portal zet per geselecteerde organisatie de CSS-variabelen, met automatisch leesbare tekstkleur (WCAG-contrast). Branding, dashboard en locatievelden vallen onder de automatische isolatietest; daarnaast controleren e2e-tests in de browser dat een andere organisatie 404 krijgt.

> **Sprint 3:** de **visitor-grens** is gebouwd. Bezoekers zijn globaal (`visitors`); een wallet hoort altijd bij één organisatie en één event (`wallets`, samengestelde FK's). Een bezoeker ziet zijn wallets bij meerdere organisaties; `{wallet}` wordt alleen opgezocht onder de eigen wallets en zet dan de tenant-context op de organisatie van die wallet. Een organisator ziet een bezoeker pas na diens keuze voor een van zijn events (`visitor_tenant_consents`). De publieke catalogus (`/public/events`) is bewust cross-tenant, maar toont alleen publieke velden van gepubliceerde events van actieve organisaties. White-label niveau 1 in de app: na het kiezen van een event neemt de app de kleuren en het logo van de organisator over. Ledger-tabellen en wallettabellen vallen onder dezelfde samengestelde-FK-regels; het ledger heeft een hash-keten per organisatie.

> **Sprint 10:** white-label en eigen apps zijn gebouwd: [`WHITE-LABEL.md`](WHITE-LABEL.md) en [`BRANDED-APPS.md`](BRANDED-APPS.md). Eigen domeinen (`organization_domains`) worden met een DNS-TXT-record geverifieerd; alleen wie het record bewijst krijgt de hostname. Een verzoek op een klantdomein is vastgezet op die organisatie (andere organisaties en het Platform Admin geven 404). Eigen apps komen uit één codebase met een build-manifest per merk (`apps/visitor-app/brands/`), niet uit flavors in de repository; de vergrendeling op een organisatie wordt door de server afgedwongen. Het pakket bepaalt welke modules een klant beheert ([`SAAS.md`](SAAS.md)). Domeinen, apps, releases, uitzonderingen en gebruik vallen onder `TenantIsolationTest`.

## 1. Tenant-hiërarchie

```mermaid
flowchart TD
    P[Platform – EventOS] --> T1[Tenant: Festival BV]
    P --> T2[Tenant: Sportclub VZW]
    T1 --> E1[Event: Zomerfestival 2027]
    T1 --> E2[Event: Wintereditie 2027]
    T2 --> E3[Event: Seizoen 2027–2028]
    E1 --> S1[Site: Hoofdterrein]
    S1 --> Z1[Zone: Backstage]
    S1 --> POS1[Verkooppunt: Bar 1]
    POS1 --> D1[Toestel POS-017]
    E1 --> LS1[Local Server]
```

| Niveau | Betekenis | Isolatie |
|---|---|---|
| **Platform** | EventOS zelf | Beheert alles via Platform Admin |
| **Tenant** | Juridische klant (organisator, club, vereniging) | **Harde isolatiegrens** voor data, gebruikers, wallets, ledger |
| **Event** | Een editie, seizoen of doorlopende werking | Logische scope binnen tenant (rechten, rapportage, settlement) |
| **Site / Zone / Verkooppunt** | Fysieke indeling | Configuratie en rapportage |
| **Vendor** (optioneel) | Externe standhouder binnen een event | Ziet alleen eigen verkooppunten en omzet |

Gebruikers (`users`) zijn globaal en krijgen toegang via `memberships` per tenant, met rollen die optioneel beperkt zijn tot één of meer events. Eén persoon kan lid zijn van meerdere tenants (bv. een freelance eventmanager).

Bezoekers (`visitors`) hebben een globale identiteit; **wallets zijn altijd tenant-gebonden** (optioneel ook event-gebonden). Een tenant ziet alleen bezoekers die bij hem een wallet of toestemming hebben, en enkel de gegevens die nodig zijn.

## 2. Isolatiemodel

**Keuze: shared database, shared schema, `tenant_id` op elke tenant-tabel** (ADR-0002).

| Optie | Voordelen | Nadelen | Keuze |
|---|---|---|---|
| Database per tenant | Sterkste isolatie | Operationeel zwaar (migraties × N, connecties), dure cross-tenant rapportage | Later optioneel voor enterprise |
| Schema per tenant | Goede isolatie | In MariaDB = database per tenant; zelfde nadelen | Nee |
| **Shared schema + `tenant_id`** | Eenvoudig, schaalbaar, één migratie | Isolatie volledig afhankelijk van applicatie + constraints | **Ja (MVP)**, met verdedigingslagen hieronder |

### 2.1 Verdedigingslagen

1. **Tenant-resolutie** (middleware, vroeg in de request):
   - Organizer: tenant uit pad `/organizations/{organization}` + verificatie van lidmaatschap. White-label host (`portal.festival.example`) moet overeenkomen met dezelfde tenant.
   - Visitor: tenant afgeleid uit de opgevraagde wallet/event; de visitor-token zelf is niet tenant-gebonden.
   - Device / Sync: tenant vast gekoppeld aan het toestel / de Local Server (uit de sleutel, niet uit de payload).
   - Integrations: tenant vast gekoppeld aan de API-key.
   - Jobs/queues: elk job-payload bevat `tenant_id`; een job-middleware zet de `TenantContext` en weigert jobs zonder.
2. **`TenantContext`** (Shared Kernel): immutable object per request/job. Geen globale mutable state die tussen requests kan lekken (belangrijk bij Octane/long-running workers: reset na elke request).
3. **Eloquent global scope** `TenantScoped` op elk tenant-model: voegt `WHERE tenant_id = ?` toe en **gooit een exception** als er geen context is. Uitschakelen (`withoutTenantScope()`) kan alleen in expliciet gemarkeerde platform-code (Platform Admin, cross-tenant jobs) en wordt gelogd.
4. **Automatisch zetten van `tenant_id`** bij create; wijzigen van `tenant_id` is verboden (model-event gooit exception).
5. **Samengestelde foreign keys** `(tenant_id, parent_id) → parent(tenant_id, id)`: de database zelf voorkomt kruisverwijzingen tussen tenants.
6. **Route-model-binding** altijd via tenant-gescopte lookups op `uuid`; onbekend of andere tenant → `404` (nooit `403`, om bestaan niet te lekken).
7. **Cache-sleutels** altijd geprefixt met `t:{tenant_id}:`; Redis-locks idem.
8. **Bestandsopslag** onder `tenants/{tenant_uuid}/…`; downloads via kortlevende signed URLs na autorisatie.
9. **Tests**: een generieke isolatietest-suite die voor elk endpoint van de organizer-, device- en integrations-grens met een principal van een andere tenant controleert dat het resultaat 404/leeg is. Draait verplicht in CI.
10. **Statische analyse**: PHPStan-regel die `DB::table()`/raw queries op tenant-tabellen zonder `tenant_id`-conditie markeert.

### 2.2 Cross-tenant functionaliteit (bewust en beperkt)

| Functie | Waar | Beveiliging |
|---|---|---|
| Platform Admin overzicht | `admin`-grens | Aparte guard, expliciete `withoutTenantScope`, audit |
| Impersonation | `admin`-grens | Zie SECURITY.md R11 |
| Platform-billing | `Billing` | Leest geaggregeerde volumes, niet individuele bezoekers |
| Bezoeker met wallets bij meerdere tenants | `visitor`-grens | Bezoeker ziet eigen wallets; tenants zien elkaar niet |

### 2.3 Noisy neighbours en schaal

- Rate limits en queue-quota per tenant.
- Zware rapportage via read replica en voorgeaggregeerde tabellen.
- Mogelijkheid om een grote tenant later naar een **dedicated database-cluster** te verplaatsen: alle queries lopen al via `tenant_id`, dus een *tenant-router* op connectie-niveau is toe te voegen zonder domeincode te wijzigen.

## 3. White-label

| Onderdeel | Mogelijkheden | Implementatie |
|---|---|---|
| Organizer Portal | Eigen domein (`portal.merk.example`), logo, kleuren, lettertypes | `organization_domains` + on-demand TLS (Caddy, `GET /public/tls-allowed`) na DNS-TXT-verificatie; Vue leest branding via `/public/app-config` en zet CSS-variabelen |
| Visitor web (opwaardeerpagina) | Eigen domein, branding, teksten | Idem |
| Visitor App | **Niveau 1:** generieke EventOS-app met tenant-branding na selectie van event. **Niveau 2:** eigen app in stores onder naam van de tenant (Flutter flavors, eigen bundle-ID, eigen store-account van de tenant of EventOS) | Build-manifest per merk in `apps/visitor-app/brands/`, toegepast met `tools/apply_brand.dart` in CI (zie `BRANDED-APPS.md`) |
| POS App | Logo/kleuren op bon en scherm | Via config-snapshot |
| E-mail / push / SMS | Afzendernaam, afzenderdomein (SPF/DKIM-verificatie), templates per taal | `notification_templates` met tenant-override; DKIM-records verificatie |
| Bonnen en facturen | Logo, juridische gegevens van tenant | Templates |
| Teksten / i18n | Overschrijven van standaardteksten | Tenant-specifieke vertaal-overrides |

**Beperkingen (security):** geen vrije HTML/JS of custom CSS-injectie in de portal (XSS-risico); alleen gestructureerde branding-waarden. Custom CSS enkel voor de publieke opwaardeerpagina, gesanitized en achter feature flag (`custom_css_allowed`).

## 4. Tenant-levenscyclus

```mermaid
stateDiagram-v2
    [*] --> Onboarding: aangemaakt door platform of self-service
    Onboarding --> Active: KYC bij PSP OK + contract getekend
    Active --> Suspended: wanbetaling / fraude / op verzoek
    Suspended --> Active
    Active --> Closing: opzegging
    Closing --> Closed: alle events gesettled, refunds afgehandeld
    Closed --> [*]: na wettelijke bewaartermijn → anonimiseren
```

- **Suspended**: geen nieuwe events of opwaarderingen; lopende refunds blijven mogelijk (bezoekers beschermen).
- **Closed**: financiële data blijft bewaard volgens wettelijke termijn; persoonsgegevens worden geanonimiseerd.

## 5. Test- en productieomgeving per tenant

Tenants bestaan apart in de **test-omgeving** (sandbox) en **productie**. Een tenant kan in test vrij experimenteren met PSP-testmodus, testtoestellen en testpolsbanden. Er is géén "testmodus" binnen productie: dat voorkomt vermenging van echte en fictieve gelden in het ledger. Zie [DEPLOYMENT.md](DEPLOYMENT.md).
