# Organizer Portal

Vue 3 + TypeScript + Tailwind CSS v4 SPA for organizers: dashboard, events (create, edit, location and times, status, archive, team), staff (invitations, roles), branding (logo, colors) and organization settings.

```bash
pnpm dev:portal
```

Runs on http://localhost:5173 and proxies `/api`, `/sanctum` and `/storage` to the backend (`EVENTOS_API_URL`, default `http://127.0.0.1:8000`). Sign-in uses Sanctum's session cookie + CSRF token: no token is stored in the browser.

See the repository README for the demo accounts.
