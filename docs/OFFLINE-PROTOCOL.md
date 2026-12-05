# EventOS – Offline Protocol

> Status: **Voorstel Sprint 0** · Protocolversie `1` · Implementatie gedeeld in `packages/dart-offline`

## 1. Doel en uitgangspunten

1. **Een kassa valt nooit stil.** Verkoop moet doorgaan zonder internet en zelfs zonder lokaal netwerk.
2. **Geen transactie gaat verloren.** Elke transactie wordt eerst duurzaam lokaal opgeslagen (write-ahead) en pas daarna als "verkocht" getoond.
3. **Geen transactie wordt dubbel geboekt.** Elke transactie heeft een op het toestel gegenereerde `tx_uuid` (UUIDv7) en een `device_seq`; de server dedupliceert.
4. **Elke transactie is herleidbaar en onweerlegbaar.** Ondertekend met de hardwaresleutel van het toestel en gekoppeld in een hash-chain per toestel.
5. **Het cloud-ledger is de enige financiële waarheid.** POS en Local Server nemen *autorisatiebeslissingen* binnen vooraf vastgelegde risicolimieten; de cloud *boekt*.
6. **Een geldige, ondertekende verkoop wordt nooit geweigerd wegens saldo.** De goederen zijn geleverd; een tekort wordt als *conflict/schuld* geregistreerd, niet weggegooid. Geweigerd worden alleen vervalste, ongeldige of na revocatie ondertekende transacties.

## 2. Werkingsmodi

| Modus | Verbinding | Saldo-autoriteit voor betalingen | Typisch |
|---|---|---|---|
| **A – Cloud online** | POS ↔ cloud (direct of via Local Server) | Cloud (`/device/authorize`) | Clubhuis, klein event met goede 4G/glasvezel |
| **B – Site online** | POS ↔ Local Server, Local Server ↔ cloud weg | Local Server (schaduwsaldo) | Festival met eigen LAN, internet valt weg |
| **C – Toestel offline** | Geen verbinding | POS zelf, binnen offline-limieten | Wifi-dode zone, stroomstoring switch |

De POS-app detecteert de modus automatisch (heartbeat elke 5 s naar Local Server, 15 s naar cloud) en toont die duidelijk aan de operator. Overgangen zijn naadloos: de outbox blijft hetzelfde.

```mermaid
stateDiagram-v2
    [*] --> CloudOnline
    CloudOnline --> SiteOnline: cloud onbereikbaar, Local Server OK
    CloudOnline --> DeviceOffline: geen netwerk
    SiteOnline --> CloudOnline: uplink hersteld
    SiteOnline --> DeviceOffline: LAN weg
    DeviceOffline --> SiteOnline: LAN hersteld
    DeviceOffline --> CloudOnline: cloud bereikbaar
    DeviceOffline --> Locked: offline-limiet of max. duur bereikt
    Locked --> SiteOnline: sync geslaagd
    Locked --> CloudOnline: sync geslaagd
```

In **Locked** blijven cash-verkopen mogelijk (instelbaar), wallet-betalingen niet.

## 3. Identiteit en sleutels

| Sleutel | Type | Waar | Doel |
|---|---|---|---|
| Device signing key | ECDSA P-256 (ES256), niet-exporteerbaar | Android Keystore / StrongBox (hardware) | Ondertekenen van envelopes en API-requests |
| Platform config key | Ed25519 | Cloud (KMS/HSM-achtig, offline backup) | Ondertekenen config-snapshots, blocklists, offline-vouchers |
| Site CA | ECDSA P-256 | Cloud, per event | mTLS tussen POS en Local Server |
| Local Server client cert | ECDSA P-256 | Local Server (TPM indien beschikbaar) | mTLS naar cloud |
| Visitor device key | ECDSA P-256 | Secure Enclave / Android Keystore | Ondertekenen offline betaal-QR |
| Lokale DB-sleutel | AES-256 (SQLCipher) | Afgeleid, opgeslagen in Keystore | Versleuteling SQLite op toestel |

**Enrollment:** Organizer genereert een eenmalige enrollmentcode (QR, 15 min geldig) → POS genereert sleutelpaar in hardware → stuurt public key + Android Key Attestation → backend verifieert, registreert `device_keys`, geeft device token. Revocatie zet `revoked_at`; propagatie via config/blocklist naar Local Servers en andere toestellen.

## 4. Transactie-envelope

Elke financiële gebeurtenis op een toestel (verkoop, void, opwaardering cash/kaart, statiegeld-retour, cash-beweging, shift open/sluit) wordt een envelope.

```json
{
  "protocol_version": 1,
  "tx_uuid": "0193a6f0-1c2d-7e3f-8a9b-0c1d2e3f4a5b",
  "type": "sale",
  "tenant": "0193…",
  "event": "0193…",
  "device": "0193…",
  "key_id": "dk_7",
  "device_seq": 18342,
  "prev_hash": "b7f1…(hex SHA-256 van vorige envelope)",
  "created_at_device": "2026-07-18T21:14:03.512Z",
  "monotonic_ms": 512330211,
  "clock_offset_ms": -420,
  "mode": "site_online",
  "operator": "0193…",
  "shift": "0193…",
  "point_of_sale": "0193…",
  "config_version": 57,
  "lines": [
    { "product": "0193…", "qty": 2, "unit_price": 350, "vat_rate_bp": 2100, "deposit": 100 }
  ],
  "total": { "amount": 900, "currency": "EUR" },
  "payments": [
    {
      "method": "wallet",
      "media": { "type": "nfc_ntag", "uid_hash": "…" },
      "amount": 900,
      "authorization": { "by": "local_server", "ref": "0193…", "balance_after": 1150 }
    }
  ]
}
```

- **Canonicalisatie**: JCS (RFC 8785) vóór hashen/ondertekenen.
- `hash = SHA-256(canonical(envelope))`; `signature = ES256(device_key, hash)`.
- `prev_hash` van de eerste envelope na enrollment = hash van de enrollment-registratie.
- Het toestel **commit de envelope eerst in SQLite** (WAL, `synchronous=FULL`) in de tabel `outbox` en pas daarna verschijnt "betaald" op het scherm.

## 5. Synchronisatie

### 5.1 Upload (push)

```mermaid
sequenceDiagram
    participant POS
    participant LS as Local Server
    participant API as Cloud /sync
    participant L as Ledger

    POS->>POS: envelope commit in SQLite outbox
    POS->>LS: POST /local/v1/transactions (batch ≤ 200)
    LS->>LS: verifieer signatuur, seq, prev_hash; schrijf in eigen journaal
    LS-->>POS: ack per tx_uuid (received_by_site)
    Note over POS: markeert "site-ack", behoudt envelope
    LS->>API: POST /sync/batches (mTLS, Idempotency-Key = batch_uuid)
    API->>API: per envelope: dedup (tx_uuid), verifieer, keten-check
    API->>L: boek journal entry (één DB-transactie per envelope)
    API-->>LS: resultaat per tx_uuid (accepted / duplicate / rejected / accepted_with_conflict)
    LS-->>POS: cloud-ack doorgeven bij volgende poll
    Note over POS: verwijdert envelope pas na cloud-ack + bewaartermijn
```

- Zonder Local Server stuurt de POS direct naar `/api/v1/sync/batches`.
- Batches zijn idempotent (`batch_uuid`); individuele envelopes zijn idempotent (`tx_uuid`). Herhalen is altijd veilig.
- Verwerking per toestel **in volgorde van `device_seq`**. Een gat (seq ontbreekt) blokkeert niet: latere envelopes worden geboekt, het gat wordt als `sequence_gap`-conflict gemeld en het toestel wordt gevraagd de ontbrekende seq opnieuw te sturen.
- Envelopes worden op het toestel pas verwijderd na cloud-ack **én** minimaal 7 dagen bewaring (of na eventafsluiting + export).

### 5.2 Download (pull)

| Stroom | Bron | Inhoud | Mechanisme |
|---|---|---|---|
| Config-snapshot | Cloud → LS → POS | Catalogus, prijzen, menu's, operators (PIN-hashes), offline-limieten, protocolinstellingen | Versie-nummer, ondertekend (Ed25519), volledig of delta |
| Blocklist | Cloud/LS → POS | Geblokkeerde media/wallets/toestellen | Monotone versie, delta-sync, ondertekend |
| Saldo-deltas | Cloud → LS | Wijzigingen in `wallet_balances` (online opwaarderingen!) | Cursor op `last_journal_entry_id` |
| Cursor | Cloud → POS/LS | Laatst geboekte `device_seq` | Voor herstel en opschonen |

POS weigert config of blocklists met ongeldige handtekening.

### 5.3 Schaduwsaldo op de Local Server

```
beschikbaar(wallet) = laatst_bekend_cloud_saldo
                     − Σ lokaal geautoriseerde, nog niet door cloud bevestigde bestedingen
                     + Σ lokaal ontvangen cash/kaart-opwaarderingen
```

- De Local Server autoriseert een wallet-betaling alleen als `beschikbaar ≥ bedrag`, en registreert de autorisatie (atomisch, SQLite-transactie) vóór het antwoord.
- Online opwaarderingen (Visitor App) komen binnen via saldo-deltas; bij een weggevallen uplink zijn die tijdelijk niet zichtbaar → de bezoeker kan zijn offline-voucher gebruiken of aan een opwaardeerpunt cash/kaart opladen.

## 6. Autorisatie per modus

| Betaalmiddel | Modus A | Modus B | Modus C |
|---|---|---|---|
| NFC-polsband (NTAG, UID) | Cloud autoriseert | Local Server autoriseert op schaduwsaldo | POS autoriseert binnen **offline-limiet per medium** (bv. max € 25 per medium per toestel, max € 500 totaal per toestel), op basis van lokaal gecachte saldi indien beschikbaar |
| NFC DESFire EV3 (fase 2) | Cloud | Local Server | Saldo-spiegel op de chip, AES-geauthenticeerd en met transactieteller → veilige offline besteding |
| Visitor App QR | Cloud | Local Server verifieert voucher + teller | POS verifieert voucher-handtekening + teller lokaal |
| Cash | Altijd | Altijd | Altijd |
| Kaart (PSP-terminal) | Altijd (terminal heeft eigen connectiviteit) | Afhankelijk van terminal | Afhankelijk van terminal (store-and-forward van de PSP, eigen risico) |

### 6.1 Offline-voucher (Visitor App QR)

1. Online vraagt de app een voucher op: `{voucher_id, wallet, event, cap_amount, valid_until, visitor_device_pubkey}` ondertekend met de **platform config key**. Het `cap_amount` wordt in het ledger **gereserveerd** (wallet → `offline_reserved` subrekening), zodat het niet dubbel uitgegeven kan worden.
2. Betalen: de app toont een QR met `{voucher, counter, amount_max, nonce, exp (60 s)}`, ondertekend met de visitor device key. De `counter` stijgt monotoon per betaling.
3. POS verifieert offline: platform-handtekening van voucher, device-handtekening, `exp`, en dat `(voucher_id, counter)` nog niet lokaal gezien is. Bedrag ≤ resterende cap volgens lokale kennis.
4. Bij sync boekt de cloud de besteding ten laste van de reservering. Hergebruik van dezelfde `(voucher_id, counter)` op een ander toestel → `duplicate`/fraude-conflict; door de reservering is het maximale verlies begrensd tot `cap_amount`.
5. Na `valid_until` wordt de ongebruikte reservering automatisch vrijgegeven.

## 7. Conflicten en afhandeling

| Conflict | Oorzaak | Automatische afhandeling | Opvolging |
|---|---|---|---|
| `duplicate` | Zelfde `tx_uuid` opnieuw ontvangen | Negeren, oorspronkelijk resultaat terugsturen | Geen |
| `overdraft` | Wallet-saldo onvoldoende bij boeking (parallelle offline besteding) | Boeken; wallet krijgt negatief saldo (schuld), wallet wordt geblokkeerd tot aanzuivering | Dashboard; verrekening bij volgende opwaardering; eventueel afschrijving (verlies organisator) |
| `blocked_media` | Medium stond op blocklist vóór `created_at_device` en toestel had die versie al | Boeken + fraude-markering | Onderzoek |
| `sequence_gap` | Ontbrekende `device_seq` | Latere envelopes boeken; gat registreren; toestel vragen opnieuw te sturen | Bij blijvend gat: incident |
| `chain_break` | `prev_hash` klopt niet | Boeken onder voorbehoud (`quarantined`), toestel schorsen | Forensisch onderzoek |
| `revoked_device` | Ondertekend door ingetrokken sleutel, na revocatietijdstip | **Weigeren** (`rejected`) | Incident |
| `invalid_signature` | Vervalst of beschadigd | **Weigeren** | Incident |
| `clock_skew` | `created_at_device` onaannemelijk (toekomst, of > max. offline duur) | Boeken met servertijd-correctie op basis van `monotonic_ms` + offset | Toestel controleren |
| `price_mismatch` | Prijs wijkt af van `config_version` | Boeken zoals ondertekend (het is wat de klant betaalde) | Melding manager |

## 8. Risicolimieten (configureerbaar per event)

| Limiet | Standaard |
|---|---|
| Max. bedrag per offline transactie (modus C) | € 50 |
| Max. offline besteding per medium per toestel (modus C) | € 25 |
| Max. cumulatief offline wallet-volume per toestel (modus C) | € 500 |
| Max. offline duur vóór Locked | 12 uur |
| Max. ongesyncte envelopes vóór Locked | 5.000 |
| Max. offline-voucher per wallet | € 50 |
| Min. config-versie | Instelbaar bij go-live |

Het **maximale financiële risico** van offline werking is hiermee per event vooraf te berekenen en wordt in het Organizer Portal getoond.

## 9. Opslag op het toestel (SQLite)

| Tabel | Doel |
|---|---|
| `outbox` | Envelopes (append-only), sync-status per envelope |
| `chain_state` | Laatste `device_seq`, `prev_hash` (in dezelfde transactie als de outbox-insert bijgewerkt) |
| `config` | Actieve ondertekende config-snapshot + versie |
| `blocklist` | Geblokkeerde media + versie |
| `balance_cache` | Laatst bekende saldi (alleen indien geleverd door LS/cloud) |
| `offline_usage` | Offline besteding per medium (voor limieten) |
| `seen_tokens` | Gebruikte `(voucher_id, counter)` |
| `shift_state` | Open shift, kaslade-telling |

SQLCipher-encryptie, WAL-modus, `synchronous=FULL`. Back-up van de outbox naar Local Server zodra die bereikbaar is (site-ack), zodat verlies/diefstal van één toestel geen transacties kost.

## 10. Testen

- Deterministische simulatie van netwerkpartities (cloud weg, LAN weg, flapping) met meerdere virtuele toestellen.
- Property-based tests: bij elke volgorde van levering en herhaling geldt *som van geboekte transacties = som van uniek ondertekende envelopes*.
- Chaos-test vóór elk groot event: stroom/netwerk uittrekken tijdens piek, daarna volledige reconciliatie.

## 11. Walletreserveringen (offline budgetten) – Sprint 4

De reservering uit §6.1 stap 1 is gebouwd; de offline voucher en het afrekenen erop nog niet.

**Wat er nu is**

| Onderdeel | Gedrag |
|---|---|
| `POST /visitor/wallets/{wallet}/reservations` (`Idempotency-Key`) | Verplaatst `amount` van `available` (2100.W) naar `offline_reserved` (2110.W): boeking D 2100.W / C 2110.W, bron `wallet_reservation`. Gekoppeld aan het toestel van het access token. |
| Limiet | Som van actieve reserveringen per wallet ≤ `eventos.reservations.max_amount` (standaard € 50, = "max. offline-voucher per wallet" uit §8). |
| Geldigheid | `expires_at` = nu + `eventos.reservations.ttl_hours` (standaard 24 u). |
| `POST …/reservations/{id}/release` | Geeft het ongebruikte deel terug: D 2110.W / C 2100.W, bron `wallet_reservation_release`. Idempotent. |
| Verlopen | `eventos:finance:maintain` geeft verlopen reserveringen vrij (status `expired`). |
| Geblokkeerde wallet | Geen nieuwe reserveringen. Bestaande blijven staan: een toestel kan ze offline al bezitten. |
| Snapshot | Het ondertekende walletsnapshot bevat `reserved_offline`, zodat de app het offline budget kan tonen. |

Gereserveerd tegoed kan online niet uitgegeven worden (de aankoopcontrole kijkt enkel naar `available`) en niet terugbetaald worden zolang het gereserveerd is. Daardoor is het maximale verlies bij dubbel offline besteden begrensd tot het gereserveerde bedrag.

**Ontwerp voor de volgende stap (nog niet gebouwd)**

1. Bij het reserveren geeft de server een voucher terug: `{voucher_id = reservering-uuid, wallet, event, cap_amount, valid_until, device_pubkey}`, ondertekend met de Ed25519-sleutel die nu al de snapshots ondertekent.
2. De POS verifieert offline voucher, toestelhandtekening, teller en resterende cap (§6.1 stap 2–3).
3. Bij sync boekt de cloud elke besteding als D 2110.W / C 4000 + 2400 + 2200 met bron `offline_transaction`, en verhoogt `wallet_reservations.consumed_amount` onder een rijlock op de reservering. Een besteding boven de resterende cap wordt een `overdraft`-conflict (§7) en wordt niet uit `available` gehaald.
4. Vrijgeven of verlopen geeft alleen `amount − consumed_amount` terug. Een reservering mag pas vrijgegeven worden als alle toestellen gesynchroniseerd zijn of de maximale offline duur (§8) verstreken is; tot dan blijft hij `active`.
5. Een reservering met offline bestedingen wordt `settled` zodra die volledig verwerkt zijn.
