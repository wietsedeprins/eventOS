# Platform Admin

Vue 3 + TypeScript + Tailwind CSS SPA voor EventOS-beheerders.

- **Dashboard:** platformstatistieken, groei per week, abonnementen per plan, organisaties die op activatie wachten, recente activiteit
- **Organisaties:** zoeken en filteren, aanmaken met uitnodiging voor de eigenaar, detail met leden, beheerders, branding en evenementen, **activeren / opschorten / sluiten** (met verplichte reden), plan wijzigen
- **Gebruikers:** zoeken en filteren, lidmaatschappen, deactiveren/heractiveren met reden (meldt de gebruiker overal af)
- **Abonnementen en plannen**, **evenementen** van alle organisaties (alleen lezen), **auditlog** met details, **platforminstellingen**

```bash
pnpm dev:admin
```

Draait op http://localhost:5174 met dezelfde proxy als het Organizer Portal.

Beveiliging:

- Alleen accounts met `is_platform_admin` komen voorbij het aanmeldscherm; andere accounts worden meteen weer afgemeld.
- De API is de echte grens: elke route onder `/api/v1/admin/*` antwoordt **404** aan niet-beheerders en aan adressen buiten `EVENTOS_ADMIN_IP_ALLOWLIST`.
- Platformbeheerders worden alleen via de console toegekend (`php artisan eventos:platform-admin`), nooit via deze UI.
- Elke wijziging komt in de append-only auditlog.

Demo-account (na `php artisan eventos:demo`): `admin@eventos.test` / `EventOS-demo-2027`.

```bash
pnpm --filter @eventos/platform-admin test
```
