# EventOS – Security

> Status: **Voorstel Sprint 0** · Security by design · Referentiekaders: OWASP ASVS 4 (niveau 2, financiële delen niveau 3), OWASP MASVS (apps), PCI DSS SAQ A, AVG/GDPR

## 1. Beveiligingsprincipes

1. **Least privilege** – voor gebruikers, toestellen, DB-gebruikers, API-keys en containers.
2. **Defense in depth** – geen enkele maatregel is de enige bescherming (bv. tenant-scope in code *én* samengestelde FK's *én* tests).
3. **Zero trust tussen componenten** – elk toestel en elke Local Server authenticeert zich cryptografisch; het netwerk (ook het event-LAN) wordt als vijandig beschouwd.
4. **Secure defaults** – MFA aan, korte sessies, alles versleuteld in transit (TLS 1.2+, bij voorkeur 1.3).
5. **Onweerlegbaarheid** – financiële acties zijn ondertekend of geaudit met actor, tijd, bron.
6. **Fail safe** – bij twijfel geen geld vrijgeven, maar ook geen verkoopgegevens weggooien.
7. **Geen geheimen in code of repository** – secrets via omgeving/secret manager; `gitleaks` in CI.

## 2. Dreigingsmodel (STRIDE, samengevat)

| Component | Spoofing | Tampering | Repudiation | Info disclosure | DoS | Elevation |
|---|---|---|---|---|---|---|
| Organizer Portal | Phishing/ATO | — | Ontkennen refund | Tenant-lek | — | Rolmisbruik |
| Platform Admin | Staff-ATO | Ledger-correctie | Impersonation | Alle tenants | — | Volledige controle |
| Visitor App | Account-overname | Vervalste QR | — | Transactiehistoriek | — | — |
| POS App | Rogue toestel | Envelope wijzigen | Kassier ontkent | Lokale DB | Toestel bricken | Operator → manager |
| Local Server | Valse LS in LAN | Saldi manipuleren | — | Cache | LAN-overbelasting | — |
| Backend API | Token-diefstal | Mass assignment | — | IDOR | Piek top-ups | Policy-bypass |
| PSP-webhooks | Vervalste webhook | — | — | — | Webhook-flood | — |
| NFC-media | Klonen UID | Chip-data | — | — | — | — |

## 3. Kritieke beveiligingsrisico's en maatregelen

| # | Risico | Kans | Impact | Maatregelen | Restrisico |
|---|---|---|---|---|---|
| **R1** | **Tenant-datalek** (ontbrekende scope, IDOR via UUID-raden of hergebruik) | Middel | Kritiek | `TenantContext` verplicht in elke request/job; Eloquent global scope die **faalt** (exception) zonder context; samengestelde FK's `(tenant_id, id)`; policies per resource; route-model-binding altijd tenant-scoped; geautomatiseerde isolatietests (elke endpoint met token van tenant B → 404); statische analyse-regel tegen raw queries zonder `tenant_id`. | Laag |
| **R2** | **Dubbele besteding offline** | Hoog | Hoog | Offline betalingen alleen tegen vooraf gereserveerde allocaties (ADR-0007), één Local Server per allocatie, `BEGIN IMMEDIATE`, limieten per transactie/wallet/terminal/offline duur, ondertekende hash-chains, conflicten voor de organisator; geen offline fallback op de POS. | Begrensd en vooraf berekenbaar |
| **R3** | **Manipulatie van het ledger** (insider, SQL-injectie, gecompromitteerde app) | Laag | Kritiek | App-DB-gebruiker zonder `UPDATE/DELETE` op ledger; triggers die mutaties weigeren; hash-chain + externe WORM-ankers; nachtelijke verificatie; migraties met aparte gebruiker en review. | Laag |
| **R4** | **Gestolen of vervalst POS-toestel** | Middel | Hoog | Niet-exporteerbare hardwaresleutel + key attestation; enrollment met eenmalige code; operator-PIN; MDM (kiosk-modus, remote wipe); revocatie propageert via blocklist; per-toestel limieten. | Middel |
| **R5** | **Klonen van NFC-polsbanden** (NTAG UID is kopieerbaar) | Middel | Hoog | UID altijd gehasht + per tenant gezouten; UID-only media alleen met online/LS-autorisatie en lage offline-limieten; detectie van gelijktijdig gebruik op verschillende locaties; fase 2: DESFire EV3 met AES-mutual-auth en diversified keys. | Middel (MVP) → Laag (fase 2) |
| **R6** | **Replay / dubbele verwerking** | Middel | Hoog | `tx_uuid` uniek, `Idempotency-Key`, `device_seq` + hash-chain, korte geldigheid QR (60 s) + teller, nonces in request-signaturen. | Laag |
| **R7** | **Race conditions op saldo** | Middel | Kritiek | Eén schrijfpad (`LedgerService`), `SELECT … FOR UPDATE` in vaste volgorde, `version`-kolom, invariant-checks, concurrency-tests. | Laag |
| **R8** | **Vervalste PSP-webhooks / redirect-manipulatie** | Middel | Kritiek | Signatuurverificatie; status altijd opnieuw ophalen via PSP-API; nooit boeken op redirect; dedup op `external_event_id`; bedrag/valuta matchen met `payment_intent`. | Laag |
| **R9** | **Interne fraude** (onterechte refunds, voids, cash-afroming, correcties) | Hoog | Hoog | Fijnmazige permissies; vier-ogen voor refunds > drempel en ledger-correcties; void-tijdslimiet + manager-PIN; shift-afsluiting met blinde telling; anomaliedetectie (void-ratio per operator); audit-log. | Middel |
| **R10** | **Account takeover** organisator/admin | Middel | Kritiek | MFA verplicht (WebAuthn voor admins); breached-password check (k-anonymity); rate limiting + lockout; melding bij nieuwe login; sessie-intrekking; admin-host met IP-allowlist/VPN. | Laag |
| **R11** | **Misbruik support-impersonation** | Laag | Hoog | Reden + ticket verplicht, max. 60 min, standaard read-only, schrijfacties vereisen extra goedkeuring; `impersonator_id` in elke audit-regel; tenant krijgt melding. | Laag |
| **R12** | **Lekken van secrets / API-keys** | Middel | Hoog | Keys alleen gehasht opgeslagen, prefix `eos_live_`/`eos_test_` (detecteerbaar door secret scanning); `gitleaks` in CI; GitHub secret scanning; rotatie; secrets in Docker secrets/ingevoegd bij deploy, niet in images. | Laag |
| **R13** | **Verwisseling test ↔ productie** | Middel | Hoog | Fysiek gescheiden infrastructuur, DB's, PSP-accounts (test mode), signing keys, site-CA's; zichtbare omgevingsbanner; test-keys werken nooit op productie (verschillende prefix + andere key store). | Laag |
| **R14** | **Compromittering Local Server** (fysieke toegang op event) | Middel | Hoog | LS is geen financiële autoriteit; POS-envelopes zijn door het toestel ondertekend (LS kan ze niet vervalsen); disk-encryptie; mTLS met kortlevend cert; geen inkomende internetpoorten; secure boot waar mogelijk; fysiek afgesloten opstelling. | Middel |
| **R15** | **Klokmanipulatie** op toestellen | Middel | Middel | Monotone teller + klokoffset bij laatste sync; max. offline duur op basis van monotone klok; servertijd is leidend voor boeking. | Laag |
| **R16** | **DDoS / overbelasting tijdens piek** | Middel | Hoog | Rate limiting per principal/IP; aparte queues (sync met prioriteit); offline-first fallback; CDN/anti-DDoS van de provider; loadtests vóór grote events; read replica. | Middel |
| **R17** | **Supply-chain-aanval** (Composer, npm, pub, Docker images) | Middel | Hoog | Lockfiles, Dependabot/Renovate, `composer audit`/`pnpm audit`/OSV-scanner, gepinde base images op digest, image-signing (cosign), SBOM per release, minimale dependencies in financiële modules. | Middel |
| **R18** | **White-label domain takeover** (dangling CNAME) | Laag | Middel | Domeinverificatie via TXT-record; periodieke DNS-check; automatisch deactiveren bij mismatch; TLS alleen voor geverifieerde domeinen. | Laag |
| **R19** | **AVG/GDPR** (overmatige data, lekken, rechten betrokkenen) | Middel | Hoog | Dataminimalisatie (anonieme polsbanden mogelijk); EU-hosting; versleuteling gevoelige velden (IBAN, telefoon) met app-level encryptie; retentie- en anonimisatiejobs; export/verwijder-functionaliteit; verwerkersovereenkomsten; DPIA vóór productie. | Laag |
| **R20** | **Regelgeving e-geld / betaaldiensten** | Middel | Kritiek | PSP-platformmodel (geen klantgeld bij EventOS), closed-loop, juridisch advies vóór lancering, volume-monitoring t.o.v. drempels. | Juridisch te bevestigen |
| **R21** | **Web-kwetsbaarheden** (XSS, CSRF, SQLi, SSRF, mass assignment) | Middel | Hoog | Vue auto-escaping, strikte CSP (geen inline scripts), CSRF via Sanctum, Eloquent/bindings, `$fillable` whitelists via Form Requests + DTO's, SSRF-bescherming bij uitgaande webhooks (geen privé-IP's), branding zonder vrije HTML/JS. | Laag |
| **R22** | **Onveilige mobiele opslag / reverse engineering** | Middel | Middel | SQLCipher, Keystore/Keychain, certificate pinning, root/jailbreak-detectie (signaal, geen garantie), geen secrets in app-binary, Play Integrity / App Attest. | Middel |

## 4. Maatregelen per laag

### 4.1 Identiteit en toegang
- Wachtwoorden: Argon2id; min. 12 tekens; breached-password check.
- MFA: TOTP en WebAuthn; verplicht voor elke rol met financiële of beheerrechten, altijd voor platform-staf.
- RBAC met permissies per resource en optioneel per event; standaardrollen: *Owner, Admin, Finance, Event Manager, Stand Manager, Support (read-only), Accountant (read-only)*.
- Gevoelige acties (refund boven drempel, ledger-correctie, payout-gegevens wijzigen, API-key aanmaken) vereisen **step-up authenticatie** (opnieuw MFA).

- **POS-toestellen (Sprint 7, ADR-0008)**: een toestel wordt eenmalig door een beheerder geregistreerd (cloudlogin, daarna wordt dat token ingetrokken: de kassa bewaart geen cloudcredential). De privésleutel van het toestel staat in de beveiligde opslag van het platform (Android Keystore / iOS Keychain, `this_device_only`), niet in de database. Back-up en apparaatoverdracht van de app-data zijn uitgeschakeld. Medewerkers melden zich aan met een persoonlijke kassa-PIN (6 cijfers, bcrypt, zwakke PIN's geweigerd) die de Local Server controleert, ook offline: 5 fouten per medewerker of 20 per toestel → 5 min blokkering. Elke betaling draagt de kassier; de Local Server weigert zonder sessie of zonder rechten op die terminal. De app vergrendelt na inactiviteit en zodra ze naar de achtergrond gaat; ontgrendelen vraagt opnieuw de PIN.
- **Logs van de kassa**: nooit QR-codes, wallet- of medium-id's, bedragen, PIN's, tokens of sleutels. Alles wat naar de log gaat (ook Flutter-foutmeldingen) passeert een redactiefilter; gestructureerde velden met gevoelige namen vallen weg (getest in `apps/pos-app/test/log_test.dart`).

### 4.2 Data
- In transit: TLS overal, HSTS (preload), mTLS voor Local Server en tussen interne diensten waar ze over het netwerk gaan.
- At rest: volume-encryptie op VPS; back-ups versleuteld (age/GPG) vóór upload; app-level encryptie (Laravel `encrypted` casts met aparte sleutel, key-rotatie ondersteund) voor IBAN, telefoonnummer, integratie-credentials, webhook-secrets.
- NFC-UID's: HMAC-SHA256 met tenant-specifieke sleutel; alleen laatste 4 tekens leesbaar.

### 4.3 Applicatie
- Validatie aan de grens (Form Requests), DTO's naar het domein; nooit `$request->all()` in modellen.
- Uitgebreide logging zonder persoonsgegevens of secrets (log-scrubbing).
- Strikte security headers: CSP, `X-Content-Type-Options`, `Referrer-Policy`, `Permissions-Policy`, `frame-ancestors 'none'`.
- Bestandsuploads: type/size-whitelist, opslag buiten webroot, viruscan voor CSV/XLSX-imports.

### 4.4 Infrastructuur
- SSH alleen met sleutels, geen root-login, fail2ban, firewall (alleen 80/443 publiek; DB/Redis alleen intern netwerk).
- Containers draaien als non-root, read-only root filesystem waar mogelijk, `no-new-privileges`.
- Aparte VPS'en en netwerken voor test en productie; productietoegang alleen voor benoemde personen, met audit.
- Back-ups getest via maandelijkse restore-oefening.

### 4.5 Secure SDLC
- Branch protection, verplichte review, signed commits (aanbevolen).
- CI: PHPStan (max), deptrac, Pest, ESLint/TS strict, `dart analyze`, SAST (Semgrep), dependency-audit, gitleaks, container-scan (Trivy).
- Threat-model-review bij elke nieuwe financiële flow.
- Externe pentest vóór eerste productie-event en daarna jaarlijks; responsible disclosure-beleid (`SECURITY.txt`).

## 5. Logging, monitoring en incident response

| Signaal | Bron | Alert |
|---|---|---|
| Ledger-invariant geschonden | Controlejobs | P1 – onmiddellijk |
| Hash-chain breuk | Nachtelijke verificatie | P1 |
| Spike in voids/refunds per operator | Anomaliedetectie | P2 |
| Veel `invalid_signature` / `revoked_device` | Sync | P1 |
| Toestel lang offline met groot volume | Heartbeats | P2 |
| Mislukte logins / MFA-fouten | Auth | P2 |
| Isolatie-exception (`TenantContext` ontbreekt) | App | P1 |

Incidentprocedure (te formaliseren): detectie → triage → inperking (toestel/sleutel/wallet intrekken, tenant suspend) → onderzoek (audit + envelopes) → herstel → melding (GDPR: 72 u aan toezichthouder indien persoonsgegevens) → post-mortem.

## 6. Melden van kwetsbaarheden

Kwetsbaarheden worden gemeld via het adres in `/.well-known/security.txt` (in te richten vóór productie). Niet melden via publieke GitHub-issues.
