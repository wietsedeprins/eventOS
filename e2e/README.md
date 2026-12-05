# End-to-end tests

Playwright-tests die het Organizer Portal en de Platform Admin in een echte browser doorlopen, tegen een draaiende backend met demo-data.

| Bestand | Wat |
|---|---|
| `portal.auth.spec.ts` | Aanmelden, foutief wachtwoord, afmelden, doorverwijzing naar login |
| `portal.isolation.spec.ts` | **Tenantgrenzen**: Stadsfeesten Noord ziet Zomerklanken niet, krijgt "niet gevonden" op elke pagina en 404 van de API bij lezen en schrijven; een medewerker ziet geen beheerpagina's |
| `portal.events.spec.ts` | Evenement aanmaken, locatie wijzigen, publiceren, annuleren, archiveren; concept verwijderen; validatie |
| `portal.branding.spec.ts` | Kleuren wijzigen en terugzetten, ongeldige kleur, medewerker kan niet wijzigen |
| `portal.experience.spec.ts` | Bezoekersapp-inhoud: dagindeling per festivaldag, FAQ in twee talen toevoegen en verwijderen, standaardtaal verplicht, medewerker kan enkel lezen |
| `portal.saas.spec.ts` | Abonnement en modules in het menu, domeinnaam toevoegen en (mislukt) verifiëren, platformdomeinen en IP's geweigerd, module buiten het pakket → 403, **tenantgrens**: een andere organisator krijgt 404 op branding, domeinen, apps en abonnement van Zomerklanken en kan niets wijzigen |
| `admin.saas.spec.ts` | Klantenoverzicht, module-uitzondering per klant (reden verplicht, terugzetten), financiën en facturatievoorbereiding, white-label-overzichten |
| `admin.console.spec.ts` | Organisator geweigerd (UI en API 404), statistieken, organisatie aanmaken, activeren en opschorten met reden, eigen account niet deactiveerbaar, instellingen |

De tests ruimen hun wijzigingen op of gebruiken unieke namen, zodat ze herhaald kunnen worden op dezelfde demo-database.

```bash
cd apps/backend && php artisan eventos:demo && php artisan serve
```

```bash
pnpm e2e
```

Playwright start de twee Vite-servers zelf (of hergebruikt ze). `EVENTOS_API_URL` wijst naar de backend, `PW_CHROMIUM_PATH` naar een eigen Chromium indien nodig. Browsers installeren: `pnpm --filter @eventos/e2e exec playwright install chromium`.
