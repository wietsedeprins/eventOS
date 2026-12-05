# Gebruikershandleiding: Organizer Portal

Voor organisatoren: beheerders, eventmanagers en medewerkers van een festival, club of vereniging. Het Portal vind je op het adres dat je van EventOS kreeg (bv. `https://portal.eventos.example`).

> **Let op (Sprint 11).** De productcatalogus, de verkooppunten, de terminals, de Local Servers, de wallets en de financiële rapporten beheer je voorlopig via de **API** (§6). Schermen daarvoor in het Portal staan op de roadmap. Alles wat hieronder als scherm beschreven staat, bestaat al.

## 1. Aanmelden en organisaties

- Meld je aan met je e-mailadres en wachtwoord. Wachtwoord vergeten? Gebruik **Wachtwoord vergeten** op het aanmeldscherm.
- Ben je lid van meerdere organisaties, dan kies je er eerst één. Je ziet alleen de gegevens van die organisatie.
- Je profiel (rechtsboven) bevat je naam, wachtwoord en kassa-PIN (voor de kassa-app, §5).

## 2. Rollen

| Rol | Kan |
|---|---|
| **Organisatiebeheerder** | Alles: leden, rollen, branding, domeinen, abonnement, alle evenementen, financiën en reconciliatie |
| **Eventmanager** | Evenementen aanmaken en beheren, programma en app-inhoud, wallets, refunds, omzet bekijken |
| **Medewerker** | Alleen de evenementen waarvoor hij is ingedeeld |

Per evenement kan je iemand bovendien als **eventmanager (evenement)** of **medewerker (evenement)** indelen (evenement → **Team**). Een medewerker van een evenement kan verkopen, opwaarderen aan de kassa en zijn eigen verkoop binnen enkele minuten annuleren. Refunds doet een eventmanager.

## 3. Schermen

| Menu | Wat je er doet |
|---|---|
| **Dashboard** | Overzicht van je evenementen en kerncijfers |
| **Evenementen** | Evenement aanmaken: naam, data, locatie, valuta |
| → Overzicht | Status en snelkoppelingen. Status: *concept* → *gepubliceerd* → *live* → *afgesloten* (of *geannuleerd*, *gearchiveerd*). Verkopen kan alleen bij *gepubliceerd* of *live* |
| → Bewerken | Gegevens, locatie, beschrijving |
| → Team | Wie werkt mee aan dit evenement, met welke rol |
| → Programma | Podia, optredens en artiesten (met vertalingen nl/en/fr) |
| → Info | FAQ, praktische info, contact |
| → Nieuws | Nieuwsberichten, optioneel als pushmelding naar de app |
| → App | Instellingen en branding van het evenement in de bezoekersapp |
| **Medewerkers** | Leden, uitnodigingen (per e-mail), rollen bekijken |
| **Branding** | Logo, kleuren, lettertype, welkomstscherm, e-mailbranding |
| **Domeinnamen** | Je eigen domein koppelen (module white-label): TXT-record toevoegen, verifiëren |
| **Eigen app** | Je eigen app in de stores (module branded app): gegevens en releases |
| **Abonnement** | Plan, modules, gebruik ten opzichte van de limieten |
| **Instellingen** | Organisatiegegevens |
| **Activiteit** | Auditlog van je organisatie: wie deed wat en wanneer |

## 4. Een evenement voorbereiden (checklist)

1. **Evenement aanmaken** (Evenementen → Nieuw).
2. **Team indelen**: eventmanagers en kassamedewerkers (Team). Elke kassamedewerker stelt een **kassa-PIN** in via zijn profiel.
3. **Programma, info en nieuws** invullen. Branding controleren in de app-preview.
4. **Catalogus en kassa's** via de API (§6): categorieën, producten met prijs en btw, verkooppunten, terminals en de toewijzing van medewerkers aan terminals.
5. **Offline beleid en Local Server** (§6.3) als je kassa's zonder internet moeten kunnen werken. Een Local Server is verplicht voor de kassa-app.
6. **Publiceren** (Overzicht → status *gepubliceerd*). Bezoekers kunnen nu opwaarderen.
7. **Testverkoop** op elke kassa met een testwallet, daarna een refund van die testverkoop.
8. Op de dag zelf: status op **live**.

## 5. Tijdens en na het evenement

- **Opwaarderen**: bezoekers doen dat online in de app. Aan een kassa kan het met cash of kaart (de betaalterminal van je provider). Het kanaal wordt geregistreerd.
- **Verloren telefoon of QR-code**: blokkeer de wallet (§6.4). Het saldo blijft staan. Na deblokkeren of een nieuw toestel kan de bezoeker verder.
- **Refunds**: van een verkoop (bonregels of alles) of van restsaldo naar de oorspronkelijke online betaling. Contant opgewaardeerd geld betaal je contant terug, buiten het systeem.
- **Na afloop**: sluit het evenement af (*afgesloten*). Controleer de omzet en de reconciliatie (§6.5) en sluit elk open verschil af met een motivatie. Er wordt nooit iets automatisch rechtgezet. Zie [FINANCIAL-CONTROLS.md](../FINANCIAL-CONTROLS.md).
- **Privacy**: bezoekers beheren hun gegevens zelf in de app. Elke raadpleging van een wallet door een medewerker wordt geregistreerd. Je bent verwerkingsverantwoordelijke voor de gegevens van je bezoekers; zie het [sjabloon privacyverklaring](../legal/PRIVACY-POLICY.md).

## 6. Beheer via de API

Alle bedragen zijn in **eurocent** (350 = € 3,50). Alle id's zijn uuid's. Aanmelden:

```bash
curl -s https://api.eventos.example/api/v1/auth/login -H 'Content-Type: application/json' \
  -d '{"email":"beheerder@voorbeeld.be","password":"…","device_name":"beheer-laptop"}'
```

Gebruik het `token` uit het antwoord als `Authorization: Bearer <token>`. Het vervalt na 12 uur. Hieronder staat `$E` voor `https://api.eventos.example/api/v1/organizations/{org}/events/{event}`. De volledige beschrijving staat in [POS.md](../POS.md) en [openapi/eventos-pos.yaml](../openapi/eventos-pos.yaml).

### 6.1 Catalogus

| Stap | Verzoek |
|---|---|
| Categorie | `POST $E/product-categories` `{"name":"Dranken","sort_order":1}` |
| Product | `POST $E/products` `{"name":"Pils 25cl","category":"<uuid>","vat_rate":"21","price":350,"deposit_amount":100}` (btw: `0`, `6`, `12`, `21`) |
| Prijs wijzigen | `POST $E/products/{product}/prices` `{"amount":400}`. De vorige prijs blijft in de historiek. Met `point_of_sale` geef je één verkooppunt een eigen prijs |
| Product uitzetten | `POST $E/products/{product}/deactivate` |

### 6.2 Verkooppunten, terminals en medewerkers

| Stap | Verzoek |
|---|---|
| Verkooppunt met 4 terminals | `POST $E/points-of-sale` `{"name":"Hoofdbar","type":"bar","terminals":4}` (type: `bar`, `food`, `cashier`, `merch`, `other`) |
| Assortiment van een verkooppunt | `PUT $E/points-of-sale/{pos}/products` `{"products":["<uuid>",…]}` |
| Medewerker toewijzen | `POST $E/terminal-assignments` `{"user":"<uuid>","point_of_sale":"<uuid>"}` of met `"terminal"` |

### 6.3 Offline werking en Local Server

| Stap | Verzoek |
|---|---|
| Beleid | `PUT $E/edge/policy`, bv. `{"wallet_allocation_amount":3000,"max_transaction_amount":5000,"max_offline_minutes":240}`. Het offline budget per wallet is het maximum dat een bezoeker zonder internet kan uitgeven |
| Local Server registreren | `POST $E/edge/servers` `{"name":"Server hoofdpodium"}`. Het antwoord bevat een eenmalige `enrollment_code` voor de [handleiding Local Server](LOCAL-SERVER.md) |
| Kassatoestel voorbereiden | `POST $E/edge/devices` `{"terminal":"<uuid>","name":"Bar 1 – tablet A"}` (of via de kassa-app, zie de [kassahandleiding](POS.md)) |
| Stand van zaken | `GET $E/edge/status`, `GET $E/edge/sync-status` |
| Afwijkingen (quarantaine) | `GET $E/edge/anomalies`, beslissen met `POST $E/edge/anomalies/{id}/resolve` `{"action":"accept"\|"write_off","note":"…"}` |
| Toestel of server intrekken | `POST $E/edge/devices/{id}/revoke`, `POST $E/edge/servers/{id}/revoke` |

### 6.4 Wallets

| Stap | Verzoek |
|---|---|
| Wallets zoeken | `GET $E/wallets` (komt in het toegangsregister) |
| Blokkeren of deblokkeren | `POST $E/wallets/{wallet}/block` of `/unblock` |
| Opwaarderen aan de kassa | `POST $E/wallets/{wallet}/topups` `{"amount":2000,"channel":"pos_cash"}` met header `Idempotency-Key` |
| Restsaldo terugbetalen | `POST $E/wallets/{wallet}/refunds` `{"amount":1250,"reason":"…"}` (zonder `amount`: alles) met header `Idempotency-Key` |

### 6.5 Financiën

| Rapport | Verzoek |
|---|---|
| Omzet van het evenement (per verkooppunt en terminal, online en offline, btw, statiegeld) | `GET $E/finance/revenue` |
| Financieel overzicht | `GET $E/finance/report` |
| Reconciliatie starten (organisatiebeheerder) | `POST /organizations/{org}/finance/reconciliations` |
| Verschillen bekijken en afsluiten | `GET /organizations/{org}/finance/discrepancies`, `POST …/discrepancies/{id}/resolve` `{"resolution":"explained","note":"…"}` |
