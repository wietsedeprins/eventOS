# Handleiding Local Server

Voor de technieker die de EventOS Local Server op de eventlocatie installeert. De Local Server keurt de betalingen van de kassa's in het netwerk van de locatie goed, ook als het internet wegvalt. Hij doet dat **alleen binnen de offline budgetten die de cloud vooraf reserveerde**, zodat er nooit meer uitgegeven kan worden dan er op een wallet staat ([OFFLINE-PROTOCOL.md](../OFFLINE-PROTOCOL.md)).

## 1. Hardware en netwerk

| | Aanbevolen |
|---|---|
| Toestel | Mini-pc of industriële pc, Linux x86-64 of arm64, 2 cores, 2 GB RAM, SSD (≥ 16 GB) |
| Stroom | **UPS** (minstens 30 min). De database is bestand tegen stroomuitval, maar een UPS voorkomt onderbrekingen |
| Netwerk | Vast privé-IP in het kassanetwerk (bv. `192.168.10.2`), bekabeld. Een publiek adres wordt geweigerd |
| Internet | Uitgaand HTTPS (poort 443) naar de API-host. Inkomend is niets nodig |
| Kassanetwerk | Afgeschermd wifi of VLAN alleen voor kassa's, client-isolatie tussen toestellen waar mogelijk |
| Klok | NTP aan. Een te grote klokafwijking wordt geweigerd (`clock_skew_seconds`) |

Op een groot terrein gebruik je één Local Server per zone, elk met zijn eigen terminals.

## 2. Installeren

Bouw het programma (of gebruik het gebouwde bestand uit de release):

```bash
cd apps/local-server && dart pub get && dart compile exe bin/local_server.dart -o eventos-local-server
```

```bash
sudo install -m 755 eventos-local-server /usr/local/bin/ && sudo useradd --system --home /var/lib/eventos eventos && sudo install -d -o eventos -m 700 /var/lib/eventos
```

## 3. Registreren (eenmalig, met internet)

1. De organisator registreert de server (`POST …/edge/servers`, zie de [gebruikershandleiding](ORGANIZER.md) §6.3) en geeft je de **eenmalige code**.
2. Registreer de server met die code:

```bash
sudo -u eventos eventos-local-server --data /var/lib/eventos enroll --cloud https://api.eventos.example/api/v1/ --code ABCD-EFGH-JKLM-NPQR --hostname 192.168.10.2
```

De server maakt een sleutelpaar en een site-CA voor de kassatoestellen, en haalt de ondertekende configuratie op: terminals, catalogus, medewerkers met de hash van hun PIN, en het beleid. De code werkt maar één keer.

## 4. Starten als dienst

`/etc/systemd/system/eventos-local-server.service`:

```ini
[Unit]
Description=EventOS Local Server
After=network-online.target
Wants=network-online.target

[Service]
User=eventos
ExecStart=/usr/local/bin/eventos-local-server --data /var/lib/eventos serve --bind 192.168.10.2 --port 8443
Restart=always
RestartSec=2
NoNewPrivileges=true
ProtectSystem=strict
ReadWritePaths=/var/lib/eventos

[Install]
WantedBy=multi-user.target
```

```bash
sudo systemctl daemon-reload && sudo systemctl enable --now eventos-local-server
```

Daarna zet je de kassatoestellen klaar ([kassahandleiding](POS.md) §2). Gebruik als adres `https://192.168.10.2:8443`.

## 5. Tijdens het evenement

```bash
sudo -u eventos eventos-local-server --data /var/lib/eventos status
```

Het commando toont de modus, de laatste synchronisatie, het aantal niet-gesynchroniseerde betalingen, de toestellen en de allocaties.

| Modus | Betekenis |
|---|---|
| `online` | Betalingen gaan direct naar de cloud |
| `offline` | Geen internet. De server keurt goed binnen de budgetten en bewaart alles lokaal (SQLite, `synchronous=FULL`) |
| `locked` | Langer offline dan `max_offline_minutes`. Er worden geen betalingen meer goedgekeurd tot er weer verbinding is |

Na een internetstoring synchroniseert de server vanzelf, in batches. Elke betaling komt **precies één keer** in de cloud, ook na een herstart of stroomuitval. De organisator volgt dat via `edge/sync-status`.

**Na het evenement**: laat de server online staan tot `status` *0 niet gesynchroniseerd* toont. Draai daarna:

```bash
sudo -u eventos eventos-local-server --data /var/lib/eventos reconcile
```

Het commando vergelijkt de lokale stand met de cloud. Een verschil komt in het verschillenregister van de organisator en wordt **nooit automatisch** rechtgezet.

Schakel de server pas uit na een geslaagde reconciliatie. Bewaar de map `/var/lib/eventos` tot de organisator de afrekening heeft afgesloten.

## 6. Problemen en incidenten

| Symptoom | Oorzaak en oplossing |
|---|---|
| Kassa's: "Geen verbinding met de Local Server" | Draait de dienst (`systemctl status eventos-local-server`)? Zit het toestel op het juiste netwerk? Is poort 8443 open in de firewall van de server? |
| `serve` weigert te starten met "public address" | `--bind` moet een privé-adres zijn (10.x, 172.16–31.x, 192.168.x) |
| Veel "boven offline limiet" | Het offline budget per wallet is te laag voor dit evenement. De organisator verhoogt `wallet_allocation_amount` (pas bij de volgende allocatie, met internet) |
| Server blijft `locked` | Het internet is te lang weg. Herstel de verbinding (bv. een 4G-router als back-up). Er is geen manier om `locked` te omzeilen: dat is bewust |
| Server gestolen of gecompromitteerd | De organisator trekt de server in (`…/edge/servers/{id}/revoke`) en roept de allocaties terug (`…/edge/allocations/{id}/recall`). De ondertekende budgetten beperken de schade tot wat al gereserveerd was. Registreer een nieuwe server met een nieuwe code |
| Schijf vol | `/var/lib/eventos` bevat de database en het WAL-bestand. Voorzie minstens 16 GB |

## 7. Veiligheid

- Alleen toestellen met een certificaat van de site-CA kunnen met de server praten (mTLS). Alleen de registratie van een toestel kan zonder certificaat, en die vraagt een eenmalige code.
- Alle betalingen worden door het toestel ondertekend en vormen een keten per toestel. De cloud controleert elke handtekening.
- De server bewaart van bezoekers alleen wallet-id's en bedragen, geen namen of e-mailadressen.
- Fysieke beveiliging: zet de server in een afgesloten ruimte of kast.
