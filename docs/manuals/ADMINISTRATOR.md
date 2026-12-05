# Beheerdershandleiding: Platform Admin

Voor het team van EventOS dat het platform beheert: klanten, abonnementen, facturatie, white-label, support en controle. Organisatoren gebruiken het Organizer Portal ([gebruikershandleiding](ORGANIZER.md)).

## 1. Toegang

- Het Platform Admin draait op een eigen host (`EVENTOS_ADMIN_HOST`). Die is alleen bereikbaar vanaf de netwerken in `EVENTOS_ADMIN_ALLOW_CIDRS` (kantoor of VPN). Daarbuiten krijg je een 404.
- Je account heeft de vlag platformbeheerder nodig. Toekennen en intrekken kan alleen op de server:

  ```bash
  docker compose -f infra/compose/docker-compose.prod.yml --env-file infra/compose/.env exec api php artisan eventos:platform-admin naam@eventos.example
  ```

  Met `--revoke` trek je de vlag in. Beide acties komen in de auditlog.
- Houd het aantal platformbeheerders zo klein mogelijk. Er is nog geen tweestapsverificatie ([SECURITY-REVIEW.md](../SECURITY-REVIEW.md), S-1), dus gebruik een uniek, lang wachtwoord met een wachtwoordbeheerder.

## 2. Schermen

| Scherm | Wat je er doet |
|---|---|
| **Dashboard** | Platformcijfers: organisaties, evenementen, gebruikers, actieve abonnementen |
| **Klanten** | Klantstatus per organisatie (proef, actief, achterstallig, opgeschort), gebruik ten opzichte van de limieten, contact |
| **Organisaties** | Organisatie aanmaken, activeren of opschorten, modules aan- en uitzetten, limieten per klant overschrijven |
| **Gebruikers** | Accounts zoeken, details bekijken (komt in het toegangsregister), account deactiveren of heractiveren |
| **Evenementen** | Alle evenementen op het platform (alleen lezen) |
| **Pakketten** | Plannen met hun prijs, modules en limieten |
| **Abonnementen** | Abonnement per organisatie: plan, periode, status |
| **Facturen** | Conceptfacturen voorbereiden uit het gebruik, aanpassingsregels, goedkeuren, vervallen verklaren, CSV-export voor de boekhouding |
| **Financiën** | Platformtotalen (opwaarderingen, verkopen, refunds, open verschillen), alleen totalen per klant |
| **Domeinnamen** | Eigen domeinen van klanten: status, uitzetten bij misbruik |
| **Eigen apps** | Branded apps: manifest, releases, status |
| **Auditlog** | Alle beheer- en geldacties op het platform, met filters |
| **Instellingen** | Platforminstellingen (onder meer de registratie van nieuwe organisaties) |

## 3. Veelvoorkomende taken

### 3.1 Een nieuwe klant activeren

1. **Organisaties → Nieuwe organisatie**, of de klant registreert zichzelf (status *in afwachting*).
2. Kies het plan (**Abonnementen**). Modules en limieten volgen het plan; afwijkingen zet je per klant (**Organisaties → detail**).
3. Laat de verwerkersovereenkomst ondertekenen ([sjabloon](../legal/DATA-PROCESSING-AGREEMENT.md)).
4. Zet de status op **actief**. De eerste beheerder krijgt een uitnodiging per e-mail.

### 3.2 Een klant opschorten

**Organisaties → detail → Status: opgeschort**, met een reden (die komt in de auditlog). Leden kunnen dan niets meer wijzigen.

Bezoekers behouden hun saldo en kunnen een terugbetaling blijven aanvragen. Geld van bezoekers wordt nooit geblokkeerd omdat de organisator achterstallig is.

### 3.3 Facturatie per maand

1. **Facturen → Voorbereiden** voor de afgelopen maand. Dat maakt concepten uit het abonnement en het gebruik (`eventos:usage:snapshot` draait elke nacht).
2. Controleer elk concept en voeg zo nodig een aanpassingsregel toe, altijd met een omschrijving.
3. **Goedkeuren**. Een goedgekeurde factuur is definitief: een fout corrigeer je met een creditnota in het boekhoudpakket.
4. **Exporteren** als CSV naar het boekhoudpakket. EventOS verstuurt zelf geen facturen.

### 3.4 Support: "ik zie mijn geld niet"

1. Vraag het wallet-id (uit de app) en het evenement.
2. Zoek de gebruiker of bezoeker op. Het toegangsregister noteert dat je de gegevens bekeek.
3. Bekijk de betaling. Een online opwaardering die bij de provider geslaagd is maar niet geboekt, verschijnt als `payments_review` in de reconciliatie (zie §4).
4. **Pas nooit zelf saldi aan.** Een correctie verloopt altijd via de organisator, met een geauditeerde handeling (refund, opwaardering aan de kassa) of via het verschillenregister ([FINANCIAL-CONTROLS.md](../FINANCIAL-CONTROLS.md) §5).

### 3.5 Een privacyverzoek afhandelen

Zie [GDPR.md](../GDPR.md) §4. Wie bekeek de gegevens van een persoon?

```
GET /api/v1/admin/privacy/access-log?subject_type=visitor&subject=<uuid>
```

Filters: `organization` en `limit`. Er is nog geen scherm voor; gebruik de API met je sessie of een token.

### 3.6 Misbruik van een eigen domein

**Domeinnamen → Uitzetten**. Caddy vraagt voor dat domein dan geen certificaat meer aan, en bestaande verzoeken krijgen een 404.

## 4. Dagelijkse controle (5 minuten)

1. **Financiën**: open reconciliatieverschillen? Neem contact op met de organisator. Het afsluiten doet de organisator; het platformteam ondersteunt.
2. Het health-rapport: staat alles op `ok`? Zie [OPERATIONS.md](../OPERATIONS.md) §3.
3. **Auditlog**: ongewone acties op het platform, zoals statuswijzigingen en toekenning van de vlag platformbeheerder.
4. Een **Local Server** van een klant al lang offline tijdens een evenement? De organisator ziet dat via `edge/status`. Bel hem bij twijfel.

## 5. Wat het Platform Admin bewust niet kan

- Saldi, boekingen of de auditlog wijzigen.
- Wachtwoorden of tokens van gebruikers bekijken.
- Kaartgegevens bekijken (EventOS bewaart die niet).
- Zonder spoor gegevens van een organisatie raadplegen: elke raadpleging van persoonsgegevens komt in het toegangsregister.
