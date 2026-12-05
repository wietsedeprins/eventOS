# EventOS – loadtest Local Server en offline sync

Uitgevoerd op 2026-12-05T18:35:38.979568Z · 8 POS-toestellen · 40 wallets · 40 betalingen per toestel per fase.

| Fase | Betalingen | Goedgekeurd | Doorvoer | p50 | p95 | max |
|---|---|---|---|---|---|---|
| Online (via Local Server naar cloud) | 320 | 320 | 60.3/s | 127 ms | 170 ms | 244 ms |
| Offline (lokaal geautoriseerd) | 320 | 320 | 62.1/s | 123 ms | 167 ms | 213 ms |

**Inhaalsynchronisatie:** 320 offline betalingen in 5.8 s (55.4 per seconde).

**Controles:** alle geslaagd · cloud-transacties: 640 · reconciliatie: balanced.
