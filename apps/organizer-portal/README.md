# Organizer Portal

Vue 3 + TypeScript + Tailwind CSS SPA voor organisatoren.

- **Dashboard:** komende evenementen, cijfers, abonnement en recente activiteit (volgens je rechten)
- **Evenementen:** aanmaken, wijzigen, locatie en tijdstippen (in de tijdzone van het event), status (publiceren, live, afsluiten, annuleren, archiveren), concept verwijderen, eventteam
- **Medewerkers:** leden, rollen toewijzen, blokkeren/verwijderen, uitnodigingen, overzicht van rollen en rechten
- **Branding:** logo uploaden, primaire en accentkleur met live voorbeeld; het portaal neemt de kleuren meteen over
- **Instellingen en activiteit:** organisatiegegevens, abonnement, auditlog
- Aanmelden, registreren (als het platform dat toelaat), wachtwoord vergeten, uitnodiging aanvaarden; wisselen tussen meerdere organisaties

```bash
pnpm dev:portal
```

Draait op http://localhost:5173 en stuurt `/api`, `/sanctum` en `/storage` door naar de backend (`EVENTOS_API_URL`, standaard `http://127.0.0.1:8000`). Aanmelden gebeurt met de sessiecookie van Sanctum + CSRF-token: er wordt geen token in de browser bewaard.

De UI verbergt wat je rol niet toelaat, maar de **API is de grens**: een andere organisatie openen geeft altijd "niet gevonden".

```bash
pnpm --filter @eventos/organizer-portal test
```
