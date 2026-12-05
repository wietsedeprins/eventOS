# EventOS – GDPR (AVG)

> Status: **Sprint 11.** Dit is een technische en organisatorische voorbereiding, **geen juridisch advies**. Laat het verwerkingsregister, de privacyverklaring en de verwerkersovereenkomst nakijken door een jurist of DPO vóór go-live (zie [GO-LIVE.md](GO-LIVE.md)).
>
> Sjablonen: [privacyverklaring](legal/PRIVACY-POLICY.md) · [verwerkersovereenkomst](legal/DATA-PROCESSING-AGREEMENT.md)

## 1. Rollen

| Gegevens | Verwerkingsverantwoordelijke | Verwerker |
|---|---|---|
| Bezoekers van een evenement (account, wallet, betalingen, aankopen) | **De organisator** van het evenement | EventOS (en de subverwerkers in §5) |
| Medewerkers van een organisator (accounts in het Portal, kassa-PIN, acties) | De organisator (werkgever) | EventOS |
| Klanten van EventOS (organisaties, contactpersonen, abonnement en facturatie) | **EventOS** | – |
| Beveiligings- en auditlogs van het platform | EventOS (gerechtvaardigd belang: beveiliging) | – |

Eén bezoekersaccount kan bij evenementen van meerdere organisatoren gebruikt worden. Per organisator wordt de toestemming apart bijgehouden (`visitor_tenant_consents`), en een organisator ziet alleen de wallets van zijn eigen evenementen.

## 2. Verwerkingsregister (art. 30)

| Verwerking | Betrokkenen | Gegevens | Doel | Grondslag | Bewaartermijn |
|---|---|---|---|---|---|
| Bezoekersaccount | Bezoekers | Naam, e-mail, wachtwoord (bcrypt), taal, toestellen, inloggegevens | Toegang tot wallet en app | Overeenkomst (art. 6.1.b) | Tot verwijdering; optioneel geanonimiseerd na inactiviteit (§3) |
| Cashless wallet en betalingen | Bezoekers | Saldo, opwaarderingen, aankopen, refunds, referentie bij de betaalprovider (**geen kaartgegevens**) | Betalen op het evenement, terugbetalen | Overeenkomst; wettelijke plicht (boekhouding) | **7 jaar** (boekhoudwet). Bij verwijdering worden ze geanonimiseerd, niet gewist |
| Offline transacties | Bezoekers, medewerkers | Wallet-id, bedrag, toestel, kassier, tijd | Betalen zonder internet, fraudecontrole | Overeenkomst; gerechtvaardigd belang | Als boekhouding |
| Pushmeldingen | Bezoekers (app) | Pushtoken, platform, taal, evenement | Nieuws en programmawijzigingen | Toestemming (OS-prompt) | Tot afmelden; inactief 12 maanden → verwijderd |
| Medewerkersaccounts | Medewerkers | Naam, e-mail, wachtwoord, rollen, kassa-PIN (bcrypt), acties | Toegang, toerekening van verkopen | Overeenkomst met de organisator | Zolang lid; acties als auditlog |
| Auditlog | Gebruikers, bezoekers | Actie, actor, IP, user agent, tijdstip | Beveiliging, financiële controle | Gerechtvaardigd belang; wettelijke plicht | Onbeperkt (append-only); **IP en user agent gewist na 12 maanden** |
| Toegangsregister | Medewerkers, bezoekers | Wie bekeek wiens gegevens, wanneer, hoeveel | Verantwoording (art. 5.2) | Wettelijke plicht | 24 maanden |
| Klantadministratie EventOS | Contactpersonen van klanten | Naam, e-mail, organisatie, abonnement | Dienstverlening, facturatie | Overeenkomst; wettelijke plicht | Looptijd + 7 jaar (facturen) |
| Controle op gelekte wachtwoorden (productie) | Gebruikers, bezoekers | De eerste 5 tekens van de SHA-1-hash van het wachtwoord (k-anonimiteit, Have I Been Pwned) | Beveiliging | Gerechtvaardigd belang | Niet bewaard |

## 3. Bewaartermijnen (automatisch)

`php artisan eventos:privacy:prune` draait dagelijks om 03:40 en zet daarna de heartbeat `privacy_prune`. Met `--dry-run` worden alleen de aantallen geteld. Instelbaar via `.env`:

| Gegevens | Standaard | Variabele |
|---|---|---|
| Toegangsregister | 24 maanden | `EVENTOS_RETENTION_ACCESS_LOG_MONTHS` |
| IP en user agent in de auditlog (de regel zelf blijft) | 12 maanden | `EVENTOS_RETENTION_AUDIT_IP_MONTHS` |
| Pushtokens zonder activiteit | 12 maanden | `EVENTOS_RETENTION_PUSH_DEVICE_MONTHS` |
| Verlopen of ingetrokken tokens en refresh-tokens | 30 dagen na het verlopen | `EVENTOS_RETENTION_TOKEN_GRACE_DAYS` |
| Wachtwoordresetlinks | 1 dag | – |
| Verlopen sessies | Na de sessieduur | `SESSION_LIFETIME` |
| **Inactieve bezoekersaccounts** anonimiseren | **Uit** (leeg). Minimaal 6 maanden; een lagere waarde wordt geweigerd (exitcode 2) | `EVENTOS_RETENTION_VISITOR_INACTIVE_MONTHS` |

Een bezoeker die nog geld tegoed heeft (saldo, lopende terugbetaling of reservering), wordt **nooit** automatisch geanonimiseerd. Anders kan het geld niet meer terugbetaald worden. Financiële records worden nooit verwijderd.

Back-ups houden een kopie 35 dagen bij. Een verwijdering is dus pas na 35 dagen uit alle back-ups verdwenen. Wordt een back-up teruggezet, dan moeten de verwijderingen van na de back-up opnieuw worden uitgevoerd. Die staan in het toegangsregister (`action = erase`).

## 4. Rechten van betrokkenen

| Recht | Bezoeker | Medewerker of klant |
|---|---|---|
| **Inzage en dataportabiliteit** (art. 15, 20) | Zelf in de app (*Profiel → Privacy → Mijn gegevens*: bekijken en kopiëren), via de API `GET /api/v1/visitor/me/export`. Dat geeft een JSON-download met profiel, toestellen, toestemmingen per organisator, wallets, transacties en refunds. Maximaal 5 keer per uur, en elke export wordt in het toegangsregister gezet | Op verzoek via support: de platformbeheerder stelt de export samen. Organisatoren zien hun leden en hun auditlog in het Portal |
| **Rectificatie** (art. 16) | Zelf: naam, taal en wachtwoord (`PATCH /visitor/me`, `PUT /visitor/me/password`) | Zelf in het Portal (profiel). Organisatiegegevens via de beheerder |
| **Wissing** (art. 17) | Zelf in de app (*Profiel → Privacy → Account verwijderen*, bevestigen met wachtwoord), via de API `DELETE /api/v1/visitor/me`. Naam, e-mail, wachtwoord, toestellen, sessies, tokens en toestemmingen worden gewist. Wallets, betalingen en boekingen blijven **geanonimiseerd** bestaan (art. 17.3.b: boekhoudplicht). Dit wordt geweigerd zolang er geld tegoed is (409 `wallet_balance_remaining`): de bezoeker vraagt dan eerst een terugbetaling aan | Account deactiveren (Platform Admin → Gebruikers). Volledige anonimisering van een medewerker is een handmatige procedure: zijn verkopen blijven aan zijn account gekoppeld voor de boekhouding |
| **Beperking, bezwaar** (art. 18, 21) | Pushmeldingen uitzetten in de app of het OS. Marketingtoestemming per organisator | Via support |
| **Geen geautomatiseerde besluitvorming** (art. 22) | Er is geen profilering. Het blokkeren van een wallet is een menselijke beslissing | – |

**Procedure bij een verzoek per e-mail**

1. Controleer de identiteit: het verzoek komt van het geregistreerde e-mailadres, of de bezoeker logt in in de app.
2. Voert de bezoeker het zelf uit in de app (export of verwijderen), dan geef je die weg aan. Anders voert support het uit en noteert het verzoek.
3. Antwoord binnen **1 maand** (eenmalig te verlengen met 2 maanden).
4. Gaat het om gegevens van één organisator, dan stuur je het verzoek door naar die organisator als verwerkingsverantwoordelijke. EventOS helpt als verwerker.

Tests: `tests/Feature/Privacy/PrivacyTest.php` (8 scenario's, onder meer dat een raadpleging door een buitenstaander niets oplevert en niets registreert) en `apps/visitor-app/test/features/auth/auth_test.dart` (export, geweigerde en geslaagde verwijdering in de app).

## 5. Subverwerkers

Vóór go-live in te vullen met de werkelijke contracten. Al deze contracten moeten **EU-hosting of passende waarborgen** hebben (SCC's, adequaatheid).

| Subverwerker | Doel | Gegevens | Locatie |
|---|---|---|---|
| Hostingprovider (VPS) | Hosting van API en database | Alles | EU, *in te vullen* |
| Object storage (off-site back-ups) | Versleutelde back-ups (age, sleutel bij EventOS) | Alles, versleuteld | EU, andere provider of regio, *in te vullen* |
| Betaalprovider (PSP) | Online opwaarderen, refunds | Bedrag, referentie, e-mail (als de PSP die vraagt); de kaartgegevens verwerkt de PSP zelf | *in te vullen*: **nog geen productieprovider gekozen** |
| E-maildienst (SMTP) | Verificatie, wachtwoordreset, uitnodigingen | Naam, e-mail | *in te vullen* |
| Firebase Cloud Messaging (Google) | Pushmeldingen | Pushtoken, berichttekst (geen naam of e-mail) | VS; SCC/DPF |
| Apple Push Notification service | Pushmeldingen iOS (via FCM) | Pushtoken | VS; SCC/DPF |
| Monitoring en logcollector | Health en logs | Technische logs, IP's | *in te vullen* |
| Slack | Kritieke alerts | Alleen id's en aantallen | VS; SCC/DPF |

## 6. Toegangsregister

`personal_data_access_logs` registreert wie persoonsgegevens raadpleegt:

| Actie | Waar |
|---|---|
| `list` | Organisator bekijkt de walletlijst van een evenement (aantal records) |
| `view` | Organisator bekijkt een wallet of de transacties ervan; platformbeheerder bekijkt een gebruiker |
| `export` | Bezoeker downloadt zijn gegevens |
| `erase` | Bezoeker verwijdert zijn account (of een automatische anonimisering) |

Per regel worden actor (gebruiker, bezoeker of systeem), betrokkene, organisatie, actie, context, aantal en tijdstip vastgelegd. Het IP wordt alleen bij gebruikers bewaard. De registratie gebeurt binnen de tenant: een organisator die buiten zijn organisatie probeert te kijken, krijgt 404 en laat geen regel achter.

Inzien: alleen platformbeheerders, via `GET /api/v1/admin/privacy/access-log?subject_type=visitor&subject=<uuid>` (ook te filteren op organisatie). Zo kan bij een inzageverzoek ook getoond worden **wie** de gegevens bekeek.

## 7. Datalekken (art. 33–34)

1. Detectie: alerts, een melding van een klant of een melding van een onderzoeker.
2. Inperken volgens het runbook in [OPERATIONS.md](OPERATIONS.md) §5.2: secrets roteren, tokens intrekken.
3. Bepalen wat er geraakt is, met de auditlog en het toegangsregister.
4. Binnen **72 uur** melden aan de GBA (Belgische Gegevensbeschermingsautoriteit). Organisatoren (de verwerkingsverantwoordelijken) **zonder onredelijke vertraging** inlichten, zoals afgesproken in de verwerkersovereenkomst.
5. Betrokkenen inlichten bij een hoog risico.
6. Elk lek registreren, ook als het niet gemeld moet worden.

## 8. Privacy by design in EventOS

- Geen kaartgegevens: opwaarderen gebeurt op de pagina van de betaalprovider.
- Gegevens zijn gescheiden per organisator (tenant-isolatie, getest).
- Het health-rapport, de alerts en de logs bevatten geen persoonsgegevens, alleen id's en aantallen.
- Pushmeldingen dragen geen persoonsgegevens; doelgroepen worden per evenement en taal bepaald.
- De Local Server bewaart van bezoekers alleen wallet-id's en bedragen, geen namen of e-mailadressen. Van medewerkers kent hij de naam en de bcrypt-hash van de kassa-PIN, zodat ze ook offline kunnen inloggen.
- De offline bundel van de bezoekersapp bevat alleen publieke evenementinformatie.
