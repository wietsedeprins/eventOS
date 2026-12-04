# @eventos/web-core

Gedeelde TypeScript zonder UI, gebruikt door het Organizer Portal en de Platform Admin.

| Bestand | Inhoud |
|---|---|
| `http.ts` | `createApiClient`: same-origin fetch met cookies, CSRF (`/sanctum/csrf-cookie` + `X-XSRF-TOKEN`, één retry bij 419), query-opbouw, `FormData`, callback bij 401 |
| `errors.ts` | `ApiError` op basis van RFC 9457 (`code`, veldfouten), `errorMessage` in het Nederlands |
| `session.ts` | `createSession`: wie is aangemeld (`/me`), login, registratie, logout |
| `cursor.ts` | `useCursorList`: cursor-paginatie met "meer laden" |
| `types.ts` | Responstypes van API v1 |
| `format.ts` | Datum/tijd in de tijdzone van het event (zomeruur-veilig), bedragen, getallen |
| `color.ts` | Hex-validatie, WCAG-contrast, leesbare tekstkleur, `applyBrand` (CSS-variabelen) |
| `labels.ts` · `permissions.ts` | Nederlandse labels voor statussen/rollen/auditacties, permissiesleutels |

```bash
pnpm --filter @eventos/web-core test
```
