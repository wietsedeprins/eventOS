# eventos_offline

Gedeelde Dart-code voor het offline betalingsprotocol v2 ([docs/OFFLINE-PROTOCOL.md](../../docs/OFFLINE-PROTOCOL.md)). Gebruikt door de Local Server en door POS-clients.

| Module | Inhoud |
|---|---|
| `protocol.dart` | `PaymentRequest` en `Authorization` (exacte JSON-bytes), `PaymentLine`, weigercodes |
| `es256.dart` | P-256-sleutels, CSR, ES256 (DER, base64url), certificaatvingerafdruk |
| `ed25519.dart` | Verificatie van platformhandtekeningen (configuratie, allocaties) |
| `qr_code.dart` | Verificatie van de `EOS1`-QR van de Visitor App |
| `sale_calculator.dart` | Bedrag, btw (half-to-even) en statiegeld, identiek aan de backend |
| `pos_client.dart` | POS-client: enrollment, outbox in SQLite, toestelketen, `pay`, `retryPending`, `abandonPending` |

**Garantie van `PosClient`**: een betaling geldt alleen als betaald wanneer er een geldig ondertekende autorisatie van de Local Server is voor precies deze `tx` en precies dit verzoek. Zonder antwoord geldt de betaling als *niet betaald*. Er is geen lokale fallback.

```bash
dart pub get && dart analyze && dart test   # inclusief de gedeelde testvectoren uit docs/test-vectors
```
