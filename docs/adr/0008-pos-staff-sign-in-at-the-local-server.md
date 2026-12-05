# ADR-0008: Kassiers melden zich aan met een kassa-PIN die de Local Server controleert

**Status**: Aanvaard (Sprint 7)

## Context

De native kassa-app moet medewerkerstoegang en rechten per verkooppunt afdwingen, ook zonder internet. Tot Sprint 6 identificeerde het mTLS-certificaat alleen het **toestel**: wie er verkocht, was onbekend, en elk geregistreerd toestel kon betalingen laten autoriseren. Een cloudlogin per medewerker kan niet: aanmelden moet werken tijdens een internetstoring, en op een gedeelde kassa wisselen medewerkers vaak.

## Beslissing

1. **Twee niveaus.** Een beheerder registreert het toestel eenmalig online (cloudlogin → evenement → verkooppunt → terminal → registratie via de Local Server). Het cloudtoken wordt meteen ingetrokken. De toestelsleutel staat in de beveiligde opslag van het platform.
2. **Kassa-PIN per medewerker.** Zes cijfers, ingesteld in het eigen profiel met het wachtwoord, opgeslagen als bcrypt (kosten 10). Zwakke PIN's worden geweigerd.
3. **De getekende configuratie draagt de rechten.** Per terminal: wie er mag verkopen (dezelfde POS-rechten als online) met de PIN-hash. Intrekken van een toewijzing of PIN bereikt de Local Server met de volgende configuratieversie.
4. **De Local Server controleert de PIN** (ook offline), houdt één sessie per toestel bij (12 u) en blokkeert na 5 fouten per medewerker of 20 per toestel gedurende 5 minuten. De hashes verlaten de Local Server niet; de kassa krijgt alleen namen.
5. **Elke betaling draagt de kassier** (`staff`, onder de toestelhandtekening). De Local Server autoriseert alleen als precies die medewerker op dat toestel aangemeld is én de terminal mag bedienen.
6. **De cloud weigert geen geld dat al geautoriseerd is.** Bij de synchronisatie wordt de kassier de verkoper van de bon als hij de terminal volgens de huidige rechten mag gebruiken; anders wordt de verkoop geboekt en gemarkeerd (`staff_not_allowed`, `staff_missing`).

## Gevolgen

- Medewerkerstoegang en rechten per verkooppunt werken zonder internet, met dezelfde bron van waarheid als online (PosAccess).
- Een gestolen toestel zonder PIN kan niets autoriseren; een gestolen PIN alleen op een geregistreerd toestel van een terminal waar die medewerker rechten heeft.
- Een PIN van 6 cijfers is zwak tegen offline brute force op de hash. De hashes staan daarom alleen in de getekende configuratie op de Local Server (zelfde vertrouwensniveau als de QR-geheimen, OFFLINE-PROTOCOL §11), nooit op de kassa.
- Een PIN- of rechtenwijziging werkt pas na de volgende configuratiesync (seconden online; bij een storing pas na herstel). Een lopende sessie blijft tot ze verloopt of de medewerker zich afmeldt.
