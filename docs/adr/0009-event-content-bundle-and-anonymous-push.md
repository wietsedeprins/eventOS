# ADR-0009: Eventinhoud als één versiebundel met ETag, pushmeldingen via anonieme toestellen

**Status**: Aanvaard (Sprint 9)

## Context

De Visitor App moet programma, FAQ en bezoekersinformatie tonen zonder internet (festivalterreinen hebben vaak slecht bereik) en wijzigingen ophalen zodra er verbinding is. Bezoekers willen programmawijzigingen en nieuws ontvangen, ook zonder EventOS-account: de meeste bezoekers maken er nooit een aan. Tegelijk mogen pushmeldingen geen persoonsgegevens vereisen en mag één organisator niet ongelimiteerd meldingen sturen.

Alternatieven die we afwogen:

- **Fijnmazige REST-endpoints per resource** met delta-sync. Meer requests, complexe conflictlogica in de app, en de inhoud is klein (enkele honderden KB).
- **Push gekoppeld aan het bezoekersaccount.** Sluit bezoekers zonder account uit en koppelt het toestel aan een persoon.
- **FCM-topics per evenement.** Eenvoudig, maar dan kan de server niet per toestel taal en favorieten respecteren of ongeldige tokens opruimen.

## Beslissing

1. **Eén publieke bundel per evenement** (`GET /public/events/{event}/content`): branding, talen, contact, podia, artiesten, optredens, FAQ, info en gepubliceerd nieuws. Elke wijziging verhoogt `content_version`; de `ETag` volgt daaruit en de app vraagt met `If-None-Match` (meestal `304`, enkele bytes).
2. **De app bewaart de laatste bundel in SQLite** en toont die offline. Ze synchroniseert bij opstart, terugkeer, herstel van de verbinding, een pushmelding en elke 10 minuten. Er zijn geen lokale wijzigingen aan inhoud, dus geen conflicten.
3. **De server rekent tijden om.** Optredens dragen UTC én wandkloktijd in de tijdzone van het evenement en de festivaldag (06:00-grens). De app heeft geen tijdzonedatabank nodig.
4. **Anonieme pushtoestellen.** Een toestel registreert zich met platform, FCM-token en taal en krijgt een id en een willekeurig secret (SHA-256 opgeslagen; token versleuteld). Abonnementen per evenement bevatten alleen keuzes (nieuws, programmawijzigingen) en favoriete optredens. Geen naam, e-mail of account.
5. **Favorieten zijn lokaal leidend.** De app bewaart ze in SQLite, markeert wijzigingen en stuurt de volledige lijst mee bij het volgende abonnement-update. De server bewaart alleen ids van optredens van dat evenement.
6. **Push na de commit, met limiet.** Meldingen gaan via een job na de databasecommit. Per evenement geldt een uurlimiet. Een programmawijziging blijft bewaard als de push geweigerd wordt.

## Gevolgen

- Offline werkt alles behalve nieuwe inhoud; de app toont duidelijk dat ze offline is.
- Eén cachebare URL per evenement maakt een CDN-cache later eenvoudig (`Cache-Control: public, max-age=60, must-revalidate`).
- Een grote bundel (duizenden optredens) wordt telkens volledig opnieuw geladen bij een wijziging. Voor de doelgroep (tot enkele honderden optredens) is dat aanvaardbaar; anders kan de bundel later per dag opgesplitst worden.
- Pushmeldingen naar favorieten vereisen dat de server weet welke optredens een anoniem toestel volgt. Dat is pseudonieme informatie en wordt verwijderd als het toestel stopt met volgen of zich verwijdert.
- Echte levering vereist Firebase-configuratie (server: service account, app: dart-defines). Zonder die configuratie logt de server meldingen en registreert de app geen token.
