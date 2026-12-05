# ADR-0007 – Offline betalingen alleen tegen vooraf gereserveerde allocaties

**Status:** Aanvaard · 2026-12-05 · Vervangt het autorisatiemodel van protocolversie 1 (modus B "schaduwsaldo" en modus C "toestel offline")

## Context
Op een festival kan de internetverbinding uitvallen. Betalingen moeten dan doorgaan. Protocolversie 1 (Sprint 0) stelde twee dingen voor:
- de Local Server zou betalingen autoriseren op een *schaduwsaldo*: een kopie van het walletsaldo van het laatste sync-moment;
- een POS zonder verbinding zou zelf mogen autoriseren, met tekorten achteraf geboekt als schuld.

Beide zijn onveilige fallbacks:
- Het schaduwsaldo is niet gereserveerd. Hetzelfde tegoed kan tegelijk online (Visitor App, andere Local Server) en offline worden uitgegeven.
- Autoriseren op de POS zelf laat elk toestel hetzelfde geld uitgeven. Het verlies is dan onbegrensd en wordt pas na de feiten zichtbaar.

## Beslissing
1. Een walletbetaling zonder cloud wordt **alleen** geautoriseerd tegen een *allocatie*:
   - een budget dat de cloud vooraf in het grootboek reserveert (D 2100.W / C 2110.W);
   - met Ed25519 ondertekend toegekend aan precies één Local Server;
   - met een vervaltijd.
2. Alleen die Local Server mag de allocatie uitgeven. Hij doet dat geserialiseerd (SQLite `BEGIN IMMEDIATE`), binnen limieten per transactie, wallet, terminal en offline duur.
3. POS-toestellen autoriseren nooit zelf. Zonder geldige, ondertekende autorisatie van de Local Server is een betaling **niet betaald**. Er is geen fallback op de POS, ook niet "voorlopig" of "onder voorbehoud".
4. Elke betaling heeft een unieke `tx` en twee handtekeningen (toestel en server), elk in een eigen hash-chain. Lokaal en centraal geldt idempotentie op `tx`.
5. De cloud geeft een allocatie pas vrij als ze elke betaling erop kent en het gemelde verbruik klopt. Records die de cloud niet automatisch kan boeken, worden conflicten voor de organisator. Ze worden nooit stil van het beschikbare tegoed gehaald.

## Alternatieven
- **Schaduwsaldo op de Local Server** (v1): eenvoudig, maar dubbele besteding met de cloud en tussen meerdere Local Servers is mogelijk. Verworpen.
- **Offline vouchers in de Visitor App** (budget op het toestel van de bezoeker, door de POS gecontroleerd): werkt zonder Local Server. Maar meerdere POS'en kunnen hetzelfde voucherbudget niet zonder gedeelde staat bewaken. Uitgesteld; kan later naast dit model komen met een cap per voucher.
- **Online-only**: veilig, maar de kassa valt stil bij elke storing. Verworpen.

## Gevolgen
+ Het maximale verlies is vooraf bekend: de som van de openstaande allocaties.
+ Een internetstoring verhindert geen betalingen die binnen de allocaties vallen (aangetoond in `apps/local-server/tool/simulate.dart`, scenario 1).
− Gereserveerd tegoed is online tijdelijk niet besteedbaar of terugbetaalbaar. Daarom zijn de caps per wallet beperkt en geeft terugroepen het tegoed terug.
− Een uitval van de Local Server stopt walletbetalingen tot herstel. Een hot standby vereist een overdrachtsprotocol voor allocaties (nog niet gebouwd).
− De Local Server bewaart QR-geheimen en een token op schijf. Wie die bemachtigt, kan tot het openstaande budget uitgeven (zie OFFLINE-PROTOCOL §11).
