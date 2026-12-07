# EventOS – Go-live checklist

> **Status op 5 december 2026: NIET klaar voor productie.** De software is technisch voorbereid (Sprint 11). Er staan nog **blokkerende punten** open (§1). Er gebeurt geen productie-uitrol zonder de expliciete goedkeuring van de product owner (§7).

Vink elk punt af met datum en naam. Een punt dat niet van toepassing is, krijgt een reden.

## 1. Blokkerende punten (moeten opgelost zijn)

| # | Punt | Waarom blokkerend | Eigenaar | ☐ |
|---|---|---|---|---|
| B1 | **Echte betaalprovider (PSP) integreren.** Alleen de sandbox-provider bestaat. Implementeer `PaymentProvider` voor de gekozen PSP (bv. Mollie, Adyen, Stripe): betaling aanmaken, opvragen, ondertekende webhooks, refunds. Doe dat met dezelfde contracttests als de sandbox | Zonder provider kan geen bezoeker echt opwaarderen. `eventos:launch:check` faalt in productie zolang de provider `sandbox` is | Development | ☐ |
| B2 | **Contract met de PSP** en KYC van de klantorganisaties, plus de keuze van het geldstroommodel (wie ontvangt het geld van bezoekers: platform of organisator), getoetst aan de regels voor betaaldiensten (PSD2, e-geld) | Wettelijk risico: zie [FINANCIAL-ARCHITECTURE.md](FINANCIAL-ARCHITECTURE.md) §6 | Management, jurist | ☐ |
| B3 | **Onafhankelijke penetratietest** op staging, met alle bevindingen van niveau hoog opgelost ([SECURITY-REVIEW.md](SECURITY-REVIEW.md), S-2) | Er beweegt echt geld | Security | ☐ |
| B4 | **Tweestapsverificatie voor platformbeheerders**, of een formeel aanvaard risico met een actieve IP-allowlist (S-1) | Een overgenomen platformaccount ziet alle klanten | Development | ☐ |
| B5 | **Juridisch nazicht** van de privacyverklaring, de verwerkersovereenkomst, het verwerkingsregister en de algemene voorwaarden ([GDPR.md](GDPR.md), [legal/](legal/)) | GDPR | Jurist of DPO | ☐ |
| B6 | **Productie-infrastructuur**: host(s), DNS, secrets, back-upsleutel in de kluis, off-site opslag. `eventos:launch:check` heeft 0 fouten | – | Ops | ☐ |
| B7 | **Restore-test geslaagd** op de productie-infrastructuur, en een DR-oefening (§5.1 van [OPERATIONS.md](OPERATIONS.md)) met de gemeten RTO genoteerd | Een back-up is pas iets waard als hij terug te zetten is | Ops | ☐ |
| B8 | **Loadtest op staging** met de productietopologie: minstens 2× de verwachte piek van het eerste evenement ([PERFORMANCE.md](PERFORMANCE.md)) | De metingen tot nu toe zijn indicatief (één ontwikkelcontainer) | Ops | ☐ |
| B9 | **Beheerschermen voor kassa en catalogus** in het Organizer Portal, **of** een afspraak dat het EventOS-team catalogus, verkooppunten, terminals, Local Servers en het offline beleid via de API inricht voor de eerste klanten ([gebruikershandleiding](manuals/ORGANIZER.md) §6) | Organisatoren kunnen dit vandaag niet zelf in een scherm | Product | ☐ |
| B10 | **Mobiele apps in de stores.** Bezoekersapp: privacylabel, verwijderen van het account in de app (✓ Sprint 11), `SNAPSHOT_PUBLIC_KEYS` van productie. Kassa-app: MDM of interne distributie | Zonder app geen QR-code bij de bezoeker | Mobile | ☐ |
| B11 | **CI volledig groen** op de releasecommit, inclusief de iOS-integratietest. De iOS-job bleef ongeveer de helft van de keren na de Xcode-build hangen tot de joblimiet van 60 minuten. Oorzaak: `flutter test` mist op de simulator soms de VM Service-regel van de app en wacht dan zonder timeout. Opgelost op 6 december 2026: de tests draaien per bestand onder een waakhond ([`tool/ios_integration_test.sh`](../apps/pos-app/tool/ios_integration_test.sh)). Die herstart een vastgelopen start, hoogstens 3 keer, en laat een hangende test snel falen, met diagnose en logs als artefact. Daarna groen in 16 minuten. Blijft open tot de releasecommit volledig groen is | Geen release met een onbekende testuitkomst | Development | ☐ |

## 2. Security

| Punt | ☐ |
|---|---|
| `APP_DEBUG=false`, `APP_ENV=production` (`eventos:launch:check`) | ☐ |
| Sandbox-betalingen uit, productieprovider ingesteld | ☐ |
| Platform Admin alleen vanaf de allowlist (Caddy en `EVENTOS_ADMIN_IP_ALLOWLIST`), getest van buitenaf (404) | ☐ |
| Aantal platformbeheerders minimaal; accounts op naam, geen gedeelde accounts | ☐ |
| Workflow `security.yml` groen: `composer audit`, `pnpm audit --prod`, OSV, gitleaks | ☐ |
| Secrets in de kluis: `APP_KEY`, DB, Redis, signeersleutel, PSP, back-upsleutel (privé alleen in de kluis) | ☐ |
| Rotatie van `APP_KEY` en de signeersleutel geoefend op staging (S-3) | ☐ |
| Firewall: alleen 80 en 443 (en SSH vanaf beheernetwerken). Database en Redis niet publiek | ☐ |
| SSH met sleutels, zonder wachtwoord en zonder root-login. Automatische beveiligingsupdates van het OS | ☐ |

## 3. Financieel

| Punt | ☐ |
|---|---|
| Testbetaling en refund van € 1 met de live provider, daarna `eventos:finance:reconcile --fail-on-discrepancies` zonder verschillen | ☐ |
| Webhook-URL en -geheim van de PSP ingesteld; een webhook met een foute handtekening wordt geweigerd (getest) | ☐ |
| Dagelijkse reconciliatie draait (heartbeat `reconciliation` is `ok`) | ☐ |
| Proces voor het verschillenregister afgesproken: wie bekijkt het dagelijks, wie sluit af ([FINANCIAL-CONTROLS.md](FINANCIAL-CONTROLS.md) §5) | ☐ |
| Refundbeleid per organisator gecommuniceerd (termijn, kosten, contant) | ☐ |
| Boekhoudkundige verwerking afgesproken met de boekhouder (export van de omzetrapporten) | ☐ |
| Offline beleid per evenement bewust gekozen (budget per wallet, maximale offline duur) | ☐ |

## 4. Infrastructuur en operations

| Punt | ☐ |
|---|---|
| Images met een onveranderlijke tag, gebouwd door CI uit de releasecommit **en gepubliceerd naar een (privé) register**. Dat publiceren bestaat nog niet: tot dan worden de images op de host gebouwd ([handleiding deployment](manuals/DEPLOYMENT.md) §2) | ☐ |
| `run --rm migrate` geslaagd, `eventos:launch:check` 0 fouten (elk aandachtspunt met een reden) | ☐ |
| Smoke test ([handleiding deployment](manuals/DEPLOYMENT.md) §4) volledig geslaagd | ☐ |
| Cron: back-up elk uur en restore-test maandelijks. De eerste back-up staat off-site | ☐ |
| Uptime-monitor op `/health` (liveness) en op het detailrapport met token. Alerts komen aan (getest) | ☐ |
| Slack-alerting voor `critical` getest (bv. door een verschil uit te lokken op staging) | ☐ |
| Logcollector ontvangt de JSON-logs van alle containers | ☐ |
| TLS-certificaten geldig, met een monitor op de vervaldatum | ☐ |
| Dienstdoende persoon en escalatie bekend tijdens het eerste evenement | ☐ |
| Statuspagina of communicatiekanaal voor storingen | ☐ |

## 5. GDPR

| Punt | ☐ |
|---|---|
| Privacyverklaring gepubliceerd en gelinkt vanuit de app en het Portal | ☐ |
| Verwerkersovereenkomst ondertekend met elke klant (vóór hun eerste evenement) | ☐ |
| Subverwerkers ingevuld en contracten in orde ([GDPR.md](GDPR.md) §5) | ☐ |
| Retentie gekozen. `EVENTOS_RETENTION_VISITOR_INACTIVE_MONTHS` bewust ingevuld of leeg gelaten. De heartbeat `privacy_prune` is `ok` | ☐ |
| Procedure voor privacyverzoeken en datalekken bekend bij support (GDPR.md §4 en §7) | ☐ |
| DPIA uitgevoerd of gemotiveerd niet nodig | ☐ |

## 6. Eerste evenement

| Punt | ☐ |
|---|---|
| Generale repetitie op staging met de echte hardware: Local Server, kassatoestellen, wifi | ☐ |
| Internetstoring geoefend (WAN-kabel eruit): kassa's gaan in offline modus, synchroniseren daarna, reconciliatie zonder verschillen | ☐ |
| Kassamedewerkers opgeleid ([kassahandleiding](manuals/POS.md)) en kassa-PIN's ingesteld | ☐ |
| Techniekers opgeleid ([handleiding Local Server](manuals/LOCAL-SERVER.md)), met een UPS en een back-upverbinding (4G) | ☐ |
| Ondersteuning van EventOS bereikbaar tijdens het hele evenement | ☐ |
| Na het evenement: reconciliatie, verschillen afgesloten, terugbetalingen opgevolgd, evaluatie | ☐ |

## 7. Goedkeuring

| Rol | Naam | Datum | Akkoord |
|---|---|---|---|
| Product owner | | | ☐ |
| Technisch verantwoordelijke | | | ☐ |
| Financieel verantwoordelijke | | | ☐ |
| DPO of jurist | | | ☐ |

Pas als **alle blokkerende punten** (§1) zijn afgevinkt en de product owner schriftelijk akkoord geeft, volgt de productie-uitrol volgens de [handleiding deployment](manuals/DEPLOYMENT.md).
