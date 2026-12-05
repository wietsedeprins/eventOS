# EventOS – SaaS-commercialisatie

> Status: **Sprint 10** · Eigenaar: module `Billing` (contract `Shared\Saas\Entitlements`)

EventOS wordt per klant (organisatie) verkocht als abonnement op een pakket. Dit document beschrijft pakketten, modules, limieten, klantstatus, gebruiksstatistieken en de facturatievoorbereiding. White-label staat in [`WHITE-LABEL.md`](WHITE-LABEL.md), de eigen apps in [`BRANDED-APPS.md`](BRANDED-APPS.md).

## 1. Pakketten en modules

Een **pakket** (`plans`) heeft een maandprijs, een transactiefee en een set modules en limieten. Organisatie, team, evenementen en basisbranding (logo, kleuren) horen bij de kern en zijn altijd inbegrepen.

| Module | Sleutel | Wat de klant ermee beheert |
|---|---|---|
| Kassa (POS) | `pos` | Producten, verkooppunten, terminals, verkopen |
| Cashless wallets | `cashless` | Wallets, opwaarderen, terugbetalingen, walletbeheer |
| Offline betalen | `offline` | Local Servers, toestellen, offline beleid |
| Event experience | `experience` | Programma, artiesten, info, FAQ, nieuws |
| Pushmeldingen | `push` | Meldingen naar bezoekers |
| White-label | `white_label` | Eigen domeinen, typografie, welkomstscherm, app-icoon, e-mailbranding |
| Eigen app | `branded_app` | Een eigen bezoekersapp in de stores |

Modulesleutels zijn stabiel: ze staan op pakketten en uitzonderingen. Bestaande pakketten kregen bij de migratie alle modules, zodat er voor huidige klanten niets verandert.

**Transactiefee** in basispunten (`transaction_fee_bps`, 150 = 1,50 %) op het netto POS-volume.

## 2. Waar een module of limiet vandaan komt

`EntitlementService` bepaalt per klant:

1. het pakket van het huidige abonnement;
2. uitzonderingen per klant, gezet door een Platform Admin (`organization_module_overrides`, `organization_limit_overrides`, altijd met reden en auditlog);
3. een opgezegd abonnement behoudt geen modules; een klant zonder abonnement valt niet onder een pakket (maatwerkcontract) en wordt zichtbaar gemarkeerd als *Zonder abonnement*, zodat dat nooit stil gebeurt.

Elke module en limiet in de API draagt een `source` (`plan`, `override`, `cancelled`, `no_plan`), zodat beheer en klant zien waarom iets aan of uit staat.

### Wat wordt geblokkeerd, en wat nooit

- **Alleen beheeracties van de organisator.** De middleware `module:<sleutel>` blokkeert schrijfacties (403 `module_not_in_plan`). Lezen blijft toegestaan, zodat een klant die een module verliest zijn gegevens blijft zien.
- **Nooit lopende operaties.** Opwaarderen en terugbetalen door bezoekers, POS-verkopen, offline synchronisatie en reconciliatie worden door een pakket nooit tegengehouden: bezoekers en geld onderweg zijn beschermd.
- De portal verbergt navigatie en tabbladen van modules die niet in het pakket zitten (`GET entitlements`), maar de server blijft de enige controle.

## 3. Limieten

| Limiet | Sleutel | Telt |
|---|---|---|
| Teamleden | `max_members` | Leden plus openstaande uitnodigingen |
| Evenementen | `max_events` | Evenementen die niet gearchiveerd of geannuleerd zijn |
| Terminals | `max_terminals` | Actieve kassaterminals over alle evenementen |

`null` betekent onbeperkt. De controle (`ensureWithinLimit`) draait in een transactie die eerst de organisatierij vergrendelt (`lockOrganization`), zodat twee gelijktijdige verzoeken niet allebei de laatste vrije plaats nemen. Over de limiet → 403 `plan_limit_reached` met `limit`, `used` en `max` in de context. Een verlaagde limiet verwijdert niets: bestaande leden, evenementen en terminals blijven werken, alleen nieuwe worden geweigerd.

## 4. Klantstatus en gebruik

**Klantstatus** wordt afgeleid uit de organisatiestatus en het huidige abonnement en nooit opgeslagen, zodat ze niet kan afwijken:

`closed` → `suspended` → `cancelled` → `past_due` → `onboarding` → `no_plan` → `trial` → `active` (eerste die past). Dezelfde regel bestaat als SQL-expressie om lijsten te filteren.

**Gebruiksstatistieken.** `eventos:usage:snapshot` (dagelijks 00:20) schrijft per klant per dag één rij in `organization_usage_daily`: leden, evenementen (totaal en live), terminals, aantal verkopen, verkoopvolume (bruto min terugbetalingen), opwaardeervolume en nieuwe wallets. Het zijn feiten, geen facturen. `eventos:billing:expire-trials` (elk uur) beëindigt verlopen proefperiodes.

## 5. Facturatievoorbereiding

EventOS **verstuurt geen facturen**. Het bereidt per maand concepten voor die een Platform Admin controleert, goedkeurt en exporteert naar de boekhouding.

- `POST admin/invoices/prepare {period: "YYYY-MM"}` berekent voor elke klant met een abonnement in die maand:
  - de pakketprijs, pro rata per dag van elk abonnementssegment (proefdagen gratis; een opgezegd abonnement loopt tot de opzegging);
  - de transactiefee: de basispunten van het pakket op het netto POS-volume van dat segment.
- De basis (`basis`: segmenten, dagen, volume) wordt bij het concept bewaard, zodat elk bedrag te herleiden is.
- Opnieuw berekenen werkt alleen concepten in status `draft` bij; **manuele correcties blijven behouden**. Goedgekeurde concepten worden nooit aangeraakt.
- **Correcties** zijn aparte regels (`kind: adjustment`) met verplichte reden, gebruiker en auditlog. Er is geen automatische correctie van verschillen (zie ADR-0009).
- Per klant en periode bestaat hoogstens één niet-geannuleerd concept (unieke index op een gegenereerde kolom). Annuleren vraagt een reden; daarna kan een nieuw concept gemaakt worden.
- Bij goedkeuren kan het factuurnummer uit de boekhouding als `external_reference` meegegeven worden. `GET admin/invoices/export?period=` geeft een CSV per factuurregel (klant, juridische naam, btw-nummer, land, bedragen in cent) voor import in de boekhouding.

## 6. Platform Admin

| Scherm | Inhoud | API |
|---|---|---|
| Klanten | Lijst met status, pakket, MRR, gebruik; filter op status en pakket | `GET admin/customers` |
| Klantdetail | Abonnement en historiek, modules en limieten met bron, uitzonderingen zetten, gebruik per dag, domeinen, apps, activiteit (auditlog) | `GET admin/customers/{organization}`, `PUT admin/organizations/{organization}/modules/{module}`, `PUT …/limits/{limit}`, `POST …/subscriptions`, `POST …/subscription/status` |
| Abonnementen | Alle abonnementen en statuswijzigingen (met reden) | `GET admin/subscriptions` |
| Pakketten | Prijs, fee, modules, limieten, volgorde | `GET`/`POST admin/plans`, `PATCH admin/plans/{plan}` |
| Financiën | MRR/ARR, MRR met betaalachterstand, proefpijplijn, volume en facturatie per maand, top klanten. Alleen totalen, nooit individuele transacties | `GET admin/finance` |
| Facturatie | Concepten per maand, detail, correcties, goedkeuren, annuleren, export | `admin/invoices…` |

De organisator ziet zijn eigen abonnement, modules, limieten en gebruik in de portal (`GET subscription`, `entitlements`, `usage`, `plans`) en kan niets aan zijn pakket wijzigen.

## 7. Tenantgrenzen

Alle SaaS-tabellen dragen `organization_id`. Organisator-endpoints lezen alleen de eigen organisatie; de beheer-endpoints staan achter `platform.admin` (404 voor alle anderen, ook op een klantdomein). `TenantIsolationTest` controleert dat een gebruiker van organisatie A geen abonnement, gebruik, domein of app van organisatie B kan lezen of wijzigen.
