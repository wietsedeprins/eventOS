# Platform Admin

Vue 3 + TypeScript + Tailwind CSS v4 SPA for EventOS staff: platform statistics, organizations (create, activate, suspend, close, change plan), users (memberships, deactivate/reactivate), subscriptions and plans, events across all tenants, the audit log and platform settings.

```bash
pnpm dev:admin
```

Runs on http://localhost:5174 with the same Vite proxy as the Organizer Portal (`/api`, `/sanctum`, `/storage` → `EVENTOS_API_URL`, default `http://127.0.0.1:8000`).

Security:

- Only accounts with `is_platform_admin` get past the login screen. Any other account is signed out right away.
- The API is the real boundary: every `/api/v1/admin/*` route answers **404** to non-admins and to addresses outside `EVENTOS_ADMIN_IP_ALLOWLIST`.
- Platform admins are granted only through the console (`php artisan eventos:platform-admin`), never through this UI.
- Every change (status, plan, settings, user status) needs a reason where relevant and is written to the append-only audit log.

Demo account (after `php artisan eventos:demo`): `admin@eventos.test` / `EventOS-demo-2027`.
