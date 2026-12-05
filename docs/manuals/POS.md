# Kassahandleiding: EventOS Kassa

Voor kassamedewerkers en voor de beheerder die de kassatoestellen klaarzet. De kassa-app draait op Android- en iOS-tablets of -telefoons en werkt **altijd via de Local Server** op de eventlocatie, ook zonder internet.

## 1. Voor je begint (beheerder)

- Er draait een Local Server op het netwerk van de locatie ([handleiding Local Server](LOCAL-SERVER.md)).
- Het verkooppunt, de terminals en de producten bestaan, en de medewerkers zijn toegewezen ([gebruikershandleiding](ORGANIZER.md) §6).
- Elke kassamedewerker heeft een **kassa-PIN** ingesteld in het Portal (profiel).
- Het toestel zit op het wifi- of LAN-netwerk van de Local Server.

## 2. Een toestel klaarzetten (eenmalig, online)

1. Open de app. Het scherm **Toestel instellen** verschijnt.
2. Meld je aan met het account van de beheerder of eventmanager.
3. Kies het **evenement**, het **verkooppunt** en de **terminal**.
4. Vul het adres van de Local Server in, bv. `https://192.168.10.2:8443`.
5. **Registreer** het toestel. Het maakt een eigen sleutel en krijgt een certificaat van de Local Server. Daarna wordt de cloudlogin van de beheerder op dit toestel **ingetrokken**: de kassa bewaart geen toegang tot je account.

Het toestel is nu gekoppeld aan deze terminal. Verplaatsen naar een andere terminal kan via **Toestel → opnieuw instellen**.

## 3. Elke dienst: aanmelden

1. Tik op je naam. Je ziet alleen de medewerkers die op deze terminal mogen werken.
2. Geef je **kassa-PIN** in. Dat werkt ook zonder internet.
3. Na een aantal foute pogingen wordt je PIN tijdelijk geblokkeerd. Vraag dan de verantwoordelijke.

De app vergrendelt na 2 minuten zonder gebruik, of zodra ze naar de achtergrond gaat. Ontgrendel met je PIN, of kies **Andere medewerker**. Elke verkoop staat op naam van wie aangemeld is.

## 4. Verkopen

1. Kies een **categorie** bovenaan.
2. **Tik op een product** om er één toe te voegen. Lang drukken haalt er één af.
3. Controleer het **winkelmandje** en het totaal.
4. **Afrekenen** opent de camera. Scan de **QR-code** in de app van de bezoeker.
5. Het resultaat vult het hele scherm:
   - **BETAALD** (groen, geluid en trilling): geef de bestelling mee. Na 3 seconden start de volgende klant.
   - **NIET BETAALD** (rood), met de reden: onvoldoende saldo, wallet geblokkeerd, QR-code verlopen, enzovoort. Er is niets aangerekend.

Laat de bezoeker bij "QR-code verlopen" de app opnieuw openen: de code ververst zichzelf.

## 5. De statusbalk

| Kleur | Betekenis | Wat doe je |
|---|---|---|
| **Groen: Online** | Alles normaal | – |
| **Oranje: Offline modus** | Geen internet op de locatie. De Local Server keurt betalingen goed binnen het offline budget van elke bezoeker | Verder verkopen. Een grote aankoop kan geweigerd worden ("boven offline limiet"): splits ze, of laat de bezoeker straks betalen |
| **Rood: Te lang offline** | Het internet is langer weg dan toegelaten | Verkoop stopt. Verwittig de verantwoordelijke |
| **Rood: Geen verbinding met de Local Server** | Het toestel bereikt de Local Server niet | Afrekenen kan **niet**. Controleer het wifi-netwerk en verwittig de technieker. Er is bewust geen noodoplossing zonder Local Server |

Het getal naast de status toont hoeveel betalingen van dit toestel nog niet in de cloud staan. Dat getal daalt vanzelf zodra er weer internet is.

## 6. Transactiehistoriek

**Historiek** toont je betalingen, ook offline, met per betaling *in de cloud* of *wacht op sync*. Een annulering of refund van een verkoop doet een eventmanager.

## 7. Als er iets misgaat

| Situatie | Wat doe je |
|---|---|
| De app crasht tijdens een betaling | Open de app opnieuw. Het scherm **Onderbroken betaling** verschijnt. Kies **Opnieuw versturen** als de klant er nog is: het is dezelfde transactie en wordt **nooit twee keer** aangerekend. Kies **Klant is weg** om alleen na te vragen of ze doorging |
| Het mandje is weg na een crash | Het mandje wordt bewaard; het komt terug na herstarten |
| De camera leest de QR-code niet | Laat de bezoeker de helderheid van zijn scherm verhogen. Houd de telefoon op 15–25 cm |
| Een toestel is gestolen of verloren | Verwittig meteen de verantwoordelijke: die trekt het toestel in (`edge/devices/{id}/revoke`). Een ingetrokken toestel kan niets meer verkopen |
| Verkeerde terminal | **Toestel → opnieuw instellen** (vraagt de beheerder) |

## 8. Veiligheid

- Deel je PIN met niemand. Elke verkoop staat op jouw naam.
- De app bewaart geen QR-codes en geen bedragen in logs, en ook geen tokens van je account.
- De sleutel van het toestel staat in de beveiligde opslag van het toestel (Keystore of Keychain) en gaat niet mee in back-ups.
