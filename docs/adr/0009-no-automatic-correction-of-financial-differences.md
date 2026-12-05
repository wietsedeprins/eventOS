# ADR-0009: Financiële verschillen worden geregistreerd, nooit automatisch gecorrigeerd

**Status**: Aanvaard (Sprint 8)

## Context

De centrale synchronisatie ontvangt betalingen die Local Servers offline autoriseerden. Lokaal en centraal kunnen verschillen:

- records komen niet, laat of dubbel aan;
- een record heeft een verkeerde handtekening of verwijst naar een allocatie die de cloud niet kent;
- een betaling is geldig getekend, maar botst met een bedrijfsregel (conflict);
- een projectie (saldo, verbruik van een allocatie) wijkt af van het grootboek.

Een systeem dat zulke verschillen zelf "rechtzet" (een ontbrekende boeking toevoegen, een verbruik aanpassen, een saldo bijstellen) verbergt fouten en fraude. Het maakt ook de cijfers onverifieerbaar.

## Beslissing

1. **Geen enkel verschil wordt automatisch gecorrigeerd.** De `Reconciler` en de sync-verwerking zijn read-only, op twee uitzonderingen na: boekingen van geldige records via de normale controles, en registraties.
2. **Quarantaine in plaats van weggooien.** Een geweigerd record wordt letterlijk bewaard in het afwijkingenregister (`edge_sync_anomalies`). Het wordt nooit geboekt.
3. **Register van reconciliatieverschillen** (`financial_discrepancies`). Elke reconciliatierun registreert wat ze vindt, ontdubbeld op vingerafdruk (controle, referentie, verwachte en werkelijke waarde, notitie). Een volgende run die het verschil niet meer vindt, noteert `cleared_at`, maar sluit het niet af. Andere cijfers vormen een nieuw verschil.
4. **Afsluiten is een auditeerbaar proces.** Altijd een persoon met de juiste rechten, altijd een notitie, altijd een auditregel.
   - Verschil `explained` (verklaard, geen boeking nodig) of `corrected`. Een correctie verwijst naar de auditeerbare beslissing of boeking die het verschil rechtzette (conflictbeslissing, refund, quarantainebeslissing). De correctie zelf gebeurt nooit in het register.
   - Quarantaine `dismiss` (niet aanrekenen) of `reprocess` (opnieuw door alle controles).
   - Conflict `accept` of `write_off` (sinds Sprint 6).
   - Review `acknowledge`.
5. **De enige automatische afsluiting**: een `review` met uitsluitend gatvlaggen wordt `gap_filled` zodra een laat record beide ketens aantoonbaar aansluit. Dat is geen financiële correctie, maar een bewezen ketenfeit. Ook deze afsluiting wordt geauditeerd.

## Gevolgen

- De reconciliatie toont `discrepancies` zolang er open conflicten of quarantaine zijn. Wat lokaal geautoriseerd en centraal niet geboekt is, is een echt verschil tot iemand beslist.
- Een allocatie met records in quarantaine wordt niet afgerekend door de Local Server. Ze loopt af op de cijfers van de cloud (`expire` na de grace-periode). Het geld keert dan terug naar de bezoeker.
- Het register groeit met elke nieuwe afwijking, niet met elke run (ontdubbeling).
- Een verschil dat verdwijnt zonder beslissing blijft zichtbaar (`still_detected: false`) tot iemand het afsluit.
