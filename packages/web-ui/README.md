# @eventos/web-ui

Herbruikbare Vue 3-componenten (Tailwind CSS v4) voor beide SPA's. Kleuren komen uit CSS-variabelen (`--brand-primary`, `--brand-accent` en hun contrastkleuren, zie `src/theme.css`), zodat de branding van een organisatie het hele portaal kleurt (white-label).

- **Layout:** `UiAppShell` (zijbalk + mobiele lade), `UiAuthLayout`, `UiPageHeader`, `UiCard`, `UiTabs`
- **Data:** `UiDataTable` (generiek, slots `cell-<kolom>`), `UiStatCard`, `UiDescriptionList`, `UiStatusBadge`, `UiBadge`, `UiEmptyState`, `UiLoadMore`, `UiAvatar`
- **Formulieren:** `UiInput`, `UiTextarea`, `UiSelect`, `UiSwitch`, `UiColorInput`, `UiFileDrop`, `UiSearchInput` (met debounce), `UiButton`
- **Feedback:** `UiModal` (focus trap, Escape), `UiConfirmHost` + `useConfirm` (met optionele verplichte reden), `UiToaster` + `useToast`, `UiAlert`, `UiSpinner`
- **Composables:** `useAsync` (laden, veldfouten, foutmelding), `useId`

Gebruik in een app: `@import '@eventos/web-ui/theme.css'` en `@source` naar `packages/web-ui/src` in de Tailwind-CSS.

```bash
pnpm --filter @eventos/web-ui test
```
