# EventOS offline simulaties

Uitgevoerd op 2026-12-05T10:42:44.090675Z — **12/12 scenario's geslaagd**, 65 controles.

Echte componenten: Laravel-backend (MariaDB `eventos_sim`), Local Server als apart proces (SQLite, HTTPS met mTLS), drie POS-clients (eigen SQLite, P-256-sleutels). Internet- en LAN-storingen via TCP-proxies; crash via SIGKILL.

## ✅ 0. Registratie en configuratie (online)

Local Server registreert zich met een eenmalige code en CSR, ontvangt een servercertificaat van de site-CA, de getekende configuratie (catalogus) en vooraf gereserveerde offline budgetten. Drie POS-toestellen registreren zich via de Local Server (mTLS-clientcertificaat); een kassier meldt zich aan met de kassa-PIN, die de Local Server ook offline controleert. _(2.4 s)_

- ✔ 3 POS-toestellen geregistreerd met een clientcertificaat van de site-CA
- ✔ zonder aangemelde kassier geen verkoop (staff_not_signed_in)
- ✔ kassa toont enkel medewerkers met rechten op dit verkooppunt (2)
- ✔ foute kassa-PIN geweigerd (invalid_pin, nog 4 pogingen)
- ✔ medewerker van een ander verkooppunt kan niet aanmelden (staff_not_allowed)
- ✔ kassier aangemeld op de 3 toestellen met de kassa-PIN
- ✔ Local Server ontving 4 getekende allocaties (Ed25519 geverifieerd)
- ✔ cloud: wallet A € 150 gereserveerd (2100 → 2110), € 50 blijft beschikbaar
- ✔ POS ontvangt de catalogus uit de getekende configuratie
- ✔ online walletbetaling via de Local Server goedgekeurd
- ✔ cloud boekte de betaling (D 2110 / C 4000+2400+2200)

## ✅ 1. DEMO — Internet valt uit

De internetverbinding van de Local Server valt weg. Betalingen die binnen het vooraf gereserveerde budget vallen, worden lokaal geautoriseerd, getekend en in het lokale grootboek bewaard; na herstel worden ze gesynchroniseerd en gereconcilieerd. _(2.2 s)_

- ✔ Local Server detecteert de storing (mode: offline)
- ✔ 8 walletbetalingen goedgekeurd ZONDER internet (getekende autorisatie geverifieerd door de POS)
- ✔ Local Server bewaart 8 niet-gesynchroniseerde transacties (hash-chain, ES256)
- ✔ cloud heeft ze nog niet ontvangen
- ✔ budget van wallet A lokaal afgeboekt (€ 31,50)
- ✔ Local Server nog steeds offline tijdens deze betalingen
- ✔ na herstel: alles gesynchroniseerd
- ✔ cloud boekte exact 8 extra verkopen (geen dubbels)
- ✔ cloud: wallet A € 200 − € 31,50 besteed; offline gereserveerd ≤ € 150 (na verbruik aangevuld)
- ✔ cloud-reconciliatie: balanced

## ✅ 2. Local Server valt uit (stroomonderbreking)

SIGKILL tijdens de werking, zonder internet. Al geautoriseerde betalingen staan op schijf (SQLite WAL, synchronous=FULL). POS-betalingen tijdens de uitval worden NIET goedgekeurd; na herstart werkt alles verder. _(1.3 s)_

- ✔ betaling vóór de crash goedgekeurd
- ✔ tijdens de uitval: NIET betaald (status onbekend, geen fallback)
- ✔ afbreken kan pas wanneer de Local Server terug is
- ✔ na herstart: alle 10 autorisaties nog aanwezig
- ✔ de onderbroken aanvraag werd nooit ontvangen → afgebroken, NIET aangerekend
- ✔ nieuwe betaling na herstart goedgekeurd
- ✔ cloud-reconciliatie: balanced

## ✅ 3. POS verliest verbinding

(a) LAN valt weg: de POS krijgt geen antwoord en toont NIET betaald. (b) Het verzoek komt aan maar het antwoord gaat verloren: opnieuw proberen met dezelfde tx levert dezelfde autorisatie op, één keer aangerekend. _(1.2 s)_

- ✔ (a) geen verbinding: NIET betaald, geen offline fallback op de POS
- ✔ (a) geen nieuwe betaling zolang de vorige onbeslist is
- ✔ (a) klant vertrokken → afgebroken, NIET aangerekend
- ✔ (b) antwoord verloren: POS toont status onbekend
- ✔ (b) Local Server had de betaling wel geautoriseerd
- ✔ (b) opnieuw proberen: dezelfde getekende autorisatie (replay)
- ✔ (b) slechts één keer afgeboekt

## ✅ 4. POS wordt opnieuw opgestart

Een POS-toestel herstart midden in een betaling. De outbox en de toestelketen (seq, prev) staan in SQLite: na de herstart wordt de openstaande betaling afgehandeld en loopt de keten verder. _(1.2 s)_

- ✔ na herstart staat de onbesliste betaling nog in de outbox
- ✔ afgehandeld met dezelfde tx
- ✔ toestelketen loopt door (seq 5 → 7)

## ✅ 5. Transactie wordt tweemaal verzonden

Exact hetzelfde getekende verzoek wordt opnieuw ingediend (en een andere inhoud met een gebruikte tx-uuid). Idempotentie op de Local Server én op de cloud. _(0.7 s)_

- ✔ Local Server: zelfde verzoek → zelfde autorisatie (replay)
- ✔ Local Server: andere inhoud met dezelfde tx → geweigerd (tx_reused)
- ✔ niets extra afgeboekt
- ✔ cloud: elke transactie exact één keer (15)

## ✅ 6. Synchronisatie wordt onderbroken

De cloud verwerkt een sync-batch maar het antwoord bereikt de Local Server niet. De Local Server stuurt dezelfde batch (zelfde batch_uuid en records) opnieuw; de cloud geeft het opgeslagen resultaat terug. _(3.9 s)_

- ✔ cloud boekte de batch, maar de Local Server kreeg geen bevestiging
- ✔ batch blijft open met dezelfde uuid
- ✔ na herzending: nog steeds exact 3 (geen dubbele boekingen)
- ✔ cloud-reconciliatie: balanced

## ✅ 7. Twee terminals gebruiken hetzelfde offline budget

Wallet D heeft € 10 offline budget. Drie terminals rekenen tegelijk € 3,50 af: de Local Server serialiseert (SQLite BEGIN IMMEDIATE) — exact twee worden goedgekeurd, de derde geweigerd. _(1.0 s)_

- ✔ exact 2 van 3 goedgekeurd
- ✔ de derde: insufficient_offline_budget
- ✔ lokaal verbruikt: 700 van 1000
- ✔ nog een betaling: geweigerd (300 < 350)
- ✔ cloud: wallet D 300 gereserveerd, nooit negatief

## ✅ 8. Ingetrokken POS-toestel

De organisator trekt een toestel in. Na de configuratie-update weigert de Local Server dat toestel (certificaat blijft technisch geldig, maar de fingerprint is niet langer actief). _(1.1 s)_

- ✔ organisator trekt Kassa 3 in
- ✔ betaling van het ingetrokken toestel geweigerd

## ✅ 9. Tijdslimiet zonder cloudcontact

Beleid: max. 1 minuut zonder cloudcontact. Na die tijd weigert de Local Server elke walletbetaling (geen onbeperkte offline periode); na herstel gaat het verder. _(64.0 s)_

- ✔ kort na de storing: nog goedgekeurd
- ✔ na 1 minuut: geweigerd (offline_too_long)
- ✔ na herstel: opnieuw goedgekeurd

## ✅ 10. Terugroepen en afrekenen van een budget

De organisator roept het offline budget van wallet A terug. De Local Server bevriest het, meldt het exacte verbruik en de cloud geeft enkel het ongebruikte deel terug aan de wallet. _(2.1 s)_

- ✔ organisator roept het budget terug
- ✔ geen betalingen meer op het teruggeroepen budget
- ✔ cloud: beschikbaar = € 200 − verbruik, niets meer gereserveerd
- ℹ verbruikt: 5600; terug naar beschikbaar: 9400; cloud: {"available":14400,"reserved_offline":0,"version":41,"as_of":"2026-12-05T10:44:14Z"}

## ✅ 11. Reconciliatie

Lokaal grootboek ⇄ cloud: per allocatie het verbruik en aantal transacties, de kop van de getekende keten, en de volledige cloud-reconciliatie (incl. de nieuwe controle offline_allocations). _(0.1 s)_

- ✔ geen verschillen per allocatie (15 gecontroleerd)
- ✔ kop van de keten identiek (seq 22)
- ✔ cloud-reconciliatie: balanced
- ✔ geen ketenbreuken of tijdsafwijkingen gemarkeerd
- ✔ synchronisatiestatus: in_sync, geen ontbrekende records
- ✔ niets in quarantaine
- ℹ cloud: {"accepted":{"count":22,"amount":9100}}; gemarkeerd voor controle: 0
- ℹ sync-status: in_sync; cloud seq 22, lokaal 22; batches {"count":11,"records":22,"last_at":"2026-12-05 10:44:13"}

