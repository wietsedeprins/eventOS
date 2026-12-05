# ADR-0011: Eigen apps van klanten uit één codebase, met runtime-configuratie

**Status**: Aanvaard (Sprint 10)

## Context

Klanten willen een bezoekersapp onder hun eigen naam en icoon in de App Store en Google Play. Tegelijk blijft de centrale EventOS-app bestaan voor alle andere organisatoren. Het aantal eigen apps kan groeien tot tientallen of honderden. Elke app moet dezelfde betaal-, offline- en beveiligingslogica hebben, en een probleem (misbruik, onbetaalde factuur, beveiligingslek) moet zonder store-release opgelost kunnen worden.

Alternatieven die we afwogen:

- **Een fork of branch per klant.** Snel voor de eerste klant, maar elke fix moet N keer overgezet worden en de apps lopen uit elkaar. Onhoudbaar voor betaalsoftware.
- **Flutter-flavors per klant in de repository** (een map met native configuratie per klant). Werkt voor enkele klanten, maar elke klant wordt een codewijziging met native bestanden en de projectbestanden groeien mee.
- **Volledig dynamische app** die alles bij het opstarten ophaalt, zonder build per klant. Kan niet: naam, icoon, bundle-id en store-account liggen vast in de build.

## Beslissing

1. **Eén codebase, één build per merk.** De centrale app en elke eigen app komen uit `apps/visitor-app`. Een build wordt een merk door `tools/apply_brand.dart`, dat een build-manifest leest en alleen de werkkopie van die build aanpast (defines, icoon, ids, naam, deep-link-schema, lettertypes).
2. **Het manifest komt van het platform.** De Platform Admin geeft het manifest uit dezelfde bron als de runtime-configuratie. Het wordt per merk bewaard in `apps/visitor-app/brands/<key>/manifest.json`, zodat elke wijziging door review gaat en de historiek in git staat. Het bevat alleen publieke gegevens.
3. **Wat kan veranderen, komt runtime.** Kleuren, logo, lettertypekeuze, welkomstscherm en beschikbaarheid haalt de app op uit `GET /public/apps/{key}/config` en bewaart ze offline. Alleen naam, icoon, ids en ingepakte lettertypes vragen een nieuwe build.
4. **Vergrendeling wordt door de server afgedwongen.** Een eigen app vraagt evenementen met een organisatiefilter; de server filtert. De app vertrouwt niet op haar eigen configuratie voor isolatie.
5. **Een levenscyclus met EventOS als poortwachter.** De organisator vraagt aan; EventOS zet de ids, bouwt, registreert releases en kan opschorten of uit roulatie nemen. Buildnummers stijgen per platform en worden in een releaseregister bijgehouden.
6. **CI bouwt per merk in een matrix**, met signeergeheimen per merk in een eigen GitHub-environment. Elke push valideert alle manifesten en bouwt een voorbeeldmerk, zodat de app nooit ongemerkt onbouwbaar wordt als eigen app.

## Gevolgen

- Een fix in de app bereikt alle eigen apps bij hun volgende build; `workflow_dispatch` met `brand: all` bouwt ze allemaal.
- Opschorten werkt meteen bij de volgende opstart of synchronisatie; een app die nooit meer online komt, blijft met haar laatste cache werken. Geld wordt niet geraakt: wallets en saldo staan op de server.
- Een eigen app kan geen eigen code of schermen hebben. Maatwerk per klant gaat via configuratie of wordt een functie voor iedereen.
- Store-accounts en reviews blijven handwerk per merk. Daarom start de productie pas na een expliciete aanvraag en bevestiging.
- Mails van het platform gebruiken nog het gedeelde schema `eventos://`. Als zowel de centrale als een eigen app geïnstalleerd is, kiest het besturingssysteem welke de link opent.
