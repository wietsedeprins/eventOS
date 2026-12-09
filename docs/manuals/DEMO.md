# Demohandleiding

Zo draai je de huidige versie van EventOS als demo op je eigen computer: het Organizer Portal, het Platform Admin, de cashless-betalingen, de offline werking en de apps. Alles draait lokaal met **demodata en sandbox-betalingen**: er wordt geen echt geld verrekend en er gaan geen e-mails naar buiten.

> Gebruik deze opstelling alleen voor demo's en tests, nooit met productiedata. `eventos:demo` weigert te draaien in productie. Een echte installatie volgt de [handleiding deployment](DEPLOYMENT.md).

## 0. Wat kun je tonen?

Bouw de demo in lagen op. Laag 1 en 2 volstaan voor de meeste presentaties.

| Laag | Wat je toont | Extra nodig | Opzettijd |
|---|---|---|---|
| **1. Webdemo** (§4) | Organizer Portal, Platform Admin, branding, team, programma, tenantgrenzen | PHP, MariaDB, Node.js | ± 20 min |
| **2. Cashless-flow** (§5) | Online opwaarderen (sandbox), afrekenen aan de kassa, dubbele betaling geweigerd, omzetrapport, reconciliatie | `jq` | + 5 min |
| **3. Offline-simulatie** (§6) | Internet valt uit, Local Server crasht, budgetten, synchronisatie, reconciliatie: automatisch, met rapport | Dart | + 10 min |
| **4. Bezoekersapp** (§7) | Wallet, opwaarderen, roterende QR-code, programma en nieuws | Flutter, Xcode of Android Studio | + 30 min |
| **5. Kassa met echte toestellen** (§8) | De kassa-app scant de QR-code, ook zonder internet | Laag 3 en 4, een tablet of telefoon | + 30 min |

## 1. Installeren (eenmalig)

### macOS

Installeer [Homebrew](https://brew.sh) als je dat nog niet hebt. Daarna:

```bash
brew install php composer mariadb node pnpm jq
```

```bash
brew services start mariadb
```

Controleer dat PHP 8.4 of nieuwer is en de nodige extensies heeft:

```bash
php -v && php -m | grep -E '^(intl|bcmath|sodium|pdo_mysql)$'
```

Je moet vier regels zien: `intl`, `bcmath`, `sodium` en `pdo_mysql`.

Redis is **niet** nodig voor de demo: cache en queue gaan naar de databank (§2).

### Linux (Debian of Ubuntu)

PHP 8.4 met de extensies `intl`, `bcmath`, `mysql`, `mbstring`, `xml`, `curl` en `zip`, plus Composer, MariaDB 10.11 of nieuwer, Node.js 22 of nieuwer met pnpm, en `jq`. Op Ubuntu 24.04 haal je PHP 8.4 uit de PPA `ondrej/php`.

### De code

Clone de repository in je **thuismap**, niet in `/opt` en zonder `sudo`. Op macOS weigert het systeem anders de toegang ("Operation not permitted").

```bash
cd ~ && git clone https://github.com/wietsedeprins/eventOS.git && cd eventOS
```

Alle commando's hieronder starten vanuit `~/eventOS`, tenzij er een `cd` staat.

## 2. Databank en backend klaarzetten (eenmalig)

**Databank.** Maak een databank en een gebruiker aan:

```bash
sudo mariadb -e "CREATE DATABASE eventos; CREATE USER 'eventos'@'localhost' IDENTIFIED BY 'secret'; CREATE USER 'eventos'@'127.0.0.1' IDENTIFIED BY 'secret'; GRANT ALL ON eventos.* TO 'eventos'@'localhost'; GRANT ALL ON eventos.* TO 'eventos'@'127.0.0.1';"
```

Op macOS met Homebrew werkt het ook zonder `sudo` (`mariadb -e "…"`). Het wachtwoord `secret` is alleen voor je eigen computer.

**Instellingen.**

```bash
cd ~/eventOS/apps/backend && cp .env.example .env
```

Open `apps/backend/.env` in een editor en zet deze twee regels zo (zonder Redis):

```
QUEUE_CONNECTION=database
CACHE_STORE=database
```

De databankgegevens in `.env.example` (`eventos` / `secret`) kloppen al.

**Installeren en sleutels aanmaken** (in `apps/backend`):

```bash
composer install
```

```bash
php artisan key:generate
```

```bash
php artisan eventos:signing-key | grep '^EVENTOS_SNAPSHOT_SIGNING_KEY=' >> .env
```

Het laatste commando maakt de sleutel waarmee de server saldo's en offline budgetten ondertekent, en zet die in `.env`.

**Tabellen en demodata:**

```bash
php artisan migrate --seed && php artisan storage:link
```

```bash
php artisan eventos:demo
```

Het laatste commando toont een tabel met de demo-accounts (§3).

### Als de databank een fout geeft

| Fout | Oplossing |
|---|---|
| `ERROR 1006 … Can't create database 'eventos' (errno: 2 …)` | De server vindt zijn datamap niet. Controleer met `sudo mariadb -e "SELECT @@datadir, @@version"` en `brew services list`. Draait er ook een `mysql`, stop die (`brew services stop mysql`) en herstart MariaDB. Bestaat de datamap niet: `brew services stop mariadb`, `mariadb-install-db --user="$(whoami)" --basedir="$(brew --prefix mariadb)" --datadir="$(brew --prefix)/var/mysql"`, `brew services start mariadb`. Hoort de map bij `root`: `sudo chown -R "$(whoami)" "$(brew --prefix)/var/mysql"` en herstart |

## 3. De demodata

Alle accounts gebruiken het wachtwoord **`EventOS-demo-2027`**.

| Account | Rol | Waar aanmelden |
|---|---|---|
| `admin@eventos.test` | Platformbeheerder (EventOS zelf) | Platform Admin |
| `beheerder@zomerklanken.test` | Organisatiebeheerder van Zomerklanken vzw | Organizer Portal |
| `eventmanager@zomerklanken.test` | Eventmanager van Zomerklanken | Organizer Portal, kassa-app (instellen) |
| `medewerker@zomerklanken.test` | Medewerker aan de Hoofdbar | Kassa (PIN **`246810`**) |
| `beheerder@stadsfeesten-noord.test` | Beheerder van een **andere** organisatie | Organizer Portal (tenantgrens tonen) |
| `bezoeker@eventos.test` | Bezoeker Noor Vermeulen | Bezoekersapp, API |

Wat er klaarstaat:

- **Zomerklanken vzw**: actief, plan Pro, rode huisstijl. Evenementen:
  - *Zomerklanken Festival 2027* (Citadelpark Gent, gepubliceerd), met drie podia, een programma, FAQ, nieuws en een kassa-opstelling;
  - *Winterklanken 2027* (concept);
  - *Zomerklanken Festival 2026* (afgelopen).
- **Kassa van het festival**: Hoofdbar (3 terminals), VIP-bar (1 terminal) en Foodstand Frit & Co (2 terminals), met dranken, eten en herbruikbare bekers. Pils kost € 3,00 plus € 0,50 waarborg.
- **Wallet van Noor**: € 32,00 beschikbaar en € 10,00 gereserveerd voor offline betalen. Ze kocht al 2 pils en een frisdrank.
- **Stadsfeesten Noord**: een tweede klant, met een eigen evenement.
- **Jeugdhuis De Kelder**: een aanvraag in afwachting.

**Opnieuw beginnen** zet alles terug naar deze beginstand (in `apps/backend`):

```bash
php artisan migrate:fresh --seed && php artisan eventos:demo
```

## 4. Laag 1: de webdemo

### 4.1 Starten

**Eenmalig: de JavaScript-pakketten installeren.** Doe dit vóór je de vensters hieronder opent, en wacht tot er `Done in …` staat:

```bash
cd ~/eventOS && pnpm install
```

Herhaal dit na elke `git pull` die `pnpm-lock.yaml` wijzigt.

Open daarna **vier terminalvensters** en laat ze open tijdens de demo.

| Venster | Commando | Wat |
|---|---|---|
| 1 | `cd ~/eventOS/apps/backend && php artisan serve` | De API op http://localhost:8000 |
| 2 | `cd ~/eventOS/apps/backend && php artisan queue:work` | Achtergrondtaken (e-mails, meldingen) |
| 3 | `cd ~/eventOS && pnpm dev:portal` | Organizer Portal op http://localhost:5173 |
| 4 | `cd ~/eventOS && pnpm dev:admin` | Platform Admin op http://localhost:5174 |

Controleer de API met `curl http://localhost:8000/api/v1/health`; je krijgt `{"status":"ok"}` terug.

E-mails, zoals uitnodigingen, worden niet verstuurd maar weggeschreven in `apps/backend/storage/logs/laravel.log`.

### 4.2 Draaiboek (± 15 minuten)

**Organizer Portal: de organisator** (http://localhost:5173, `beheerder@zomerklanken.test`)

1. **Dashboard**: kerncijfers, komende evenementen, het abonnement (Pro, € 149 per maand) en de recente activiteit.
2. **Evenementen → Zomerklanken Festival 2027**. Toon de tabbladen:
   - **Overzicht**: locatie met kaart en planning;
   - **Bewerken**;
   - **Team**: wie aan dit evenement werkt;
   - **Programma**: podia en optredens;
   - **Info & FAQ**;
   - **Nieuws & push**;
   - **App**: wat de bezoekersapp toont.
   De knoppen **Live zetten** en **Terug naar concept** tonen de levenscyclus van een evenement.
3. **Branding**: pas een kleur of het logo aan. De bezoekersapp neemt de huisstijl van de organisator over.
4. **Medewerkers**: nodig iemand uit met een rol. De uitnodiging verschijnt in `laravel.log`.
5. **Abonnement** en **Domeinnamen**: het SaaS-gedeelte (plan, limieten, eigen domein).
6. **Activiteit**: elke beheeractie staat in de auditlog.

**Tenantgrens: een andere organisator**

1. Meld je af en meld je aan als `beheerder@stadsfeesten-noord.test`. Je ziet alleen Stadsfeesten Noord.
2. Plak de adresbalk-URL van Zomerklanken uit stap 1 (`…/o/<id>`). Je krijgt **"Pagina niet gevonden"**: een organisator ziet de gegevens van een andere organisatie nooit, en kan zelfs niet nagaan of ze bestaat.

**Platform Admin: het EventOS-team** (http://localhost:5174, `admin@eventos.test`)

1. **Dashboard**: platformcijfers.
2. **Klantenoverzicht** en **Organisaties**: klantstatus, gebruik ten opzichte van de limieten, modules aan of uit. Jeugdhuis De Kelder wacht op activatie.
3. **Financiën**: MRR, ARR en het kassavolume per maand, alleen als totalen per klant.
4. **Facturatievoorbereiding**: conceptfacturen uit abonnement en gebruik.
5. **Auditlog**: alle acties op het platform.
6. Probeer je aan te melden als `beheerder@zomerklanken.test`: **"Geen toegang"**. Alleen platformbeheerders komen binnen.

**Wat (nog) geen scherm heeft.** Catalogus, verkooppunten, terminals, Local Servers, het offline beleid en de financiële rapporten van een evenement beheer je via de API ([gebruikershandleiding](ORGANIZER.md) §6). Laag 2 toont die vanuit de terminal.

## 5. Laag 2: de cashless-flow in de terminal

Dit toont de kern van het platform met echte API-aanroepen: de bezoeker waardeert op, de kassa rekent af, en de organisator ziet omzet en reconciliatie. Gebruik een **vijfde terminalvenster**; de vier van §4 blijven draaien. Plak de blokken één voor één.

Alle bedragen zijn in **eurocent** (`2000` = € 20,00).

**Voorbereiding:**

```bash
API=http://localhost:8000/api/v1; PW=EventOS-demo-2027
```

```bash
key() { echo "demo-$(date +%s)-$RANDOM$RANDOM"; }
```

### 5.1 De bezoeker meldt zich aan en bekijkt haar saldo

```bash
VT=$(curl -s -X POST $API/visitor/auth/login -H 'Content-Type: application/json' -d "{\"email\":\"bezoeker@eventos.test\",\"password\":\"$PW\"}" | jq -r .auth.access_token)
```

```bash
W=$(curl -s $API/visitor/wallets -H "Authorization: Bearer $VT" | jq -r '.data[0].id'); curl -s $API/visitor/wallets/$W -H "Authorization: Bearer $VT" | jq .data.balance
```

Je ziet `"available": 3200` (€ 32) en `"reserved_offline": 1000`.

### 5.2 Online opwaarderen (sandbox)

```bash
curl -s -X POST $API/visitor/wallets/$W/topups -H "Authorization: Bearer $VT" -H "Idempotency-Key: $(key)" -H 'Content-Type: application/json' -d '{"amount":2000}' | jq '.data | {status, checkout: .payment.checkout_url}'
```

Open de `checkout`-URL in je browser. Dat is de betaalpagina van de **sandbox**: geen kaartgegevens, geen echt geld. Klik **Betalen**. Vraag het saldo daarna opnieuw op met het tweede commando van §5.1: het is nu `5200`. Het saldo verandert pas nadat de betaalprovider de betaling bevestigt, nooit op basis van wat de app zegt.

Probeer ook **Betaling laten mislukken**: het saldo blijft dan ongewijzigd.

### 5.3 De kassa rekent af

Meld je aan als medewerker en zoek het evenement, de terminal en twee producten op:

```bash
OT=$(curl -s -X POST $API/auth/login -H 'Content-Type: application/json' -d "{\"email\":\"medewerker@zomerklanken.test\",\"password\":\"$PW\",\"device_name\":\"demo\"}" | jq -r .auth.token); H=(-H "Authorization: Bearer $OT" -H 'Accept: application/json' -H 'Content-Type: application/json')
```

```bash
ORG=$(curl -s $API/me/organizations "${H[@]}" | jq -r '.data[].organization | select(.slug=="zomerklanken") | .id'); EV=$(curl -s $API/organizations/$ORG/events "${H[@]}" | jq -r '.data[] | select(.slug=="zomerklanken-festival-2027") | .id'); E=$API/organizations/$ORG/events/$EV
```

```bash
TID=$(curl -s $E/pos/terminals "${H[@]}" | jq -r '.data[0].id'); CAT=$(curl -s $E/pos/terminals/$TID/catalog "${H[@]}"); echo "$CAT" | jq -r '.data.products[] | "\(.name): \(.price) cent"'
```

```bash
PILS=$(echo "$CAT" | jq -r '.data.products[] | select(.name=="Pils 25cl") | .id'); FRIS=$(echo "$CAT" | jq -r '.data.products[] | select(.name=="Frisdrank") | .id')
```

Reken 2 pils en een frisdrank af (€ 9,00, waarvan € 1,00 bekerwaarborg):

```bash
K=$(key); SALE="{\"wallet\":\"$W\",\"items\":[{\"product\":\"$PILS\",\"quantity\":2},{\"product\":\"$FRIS\",\"quantity\":1}]}"
```

```bash
curl -s -X POST $E/pos/terminals/$TID/sales "${H[@]}" -H "Idempotency-Key: $K" -d "$SALE" | jq -c '.data | {number, amount, vat_amount, deposit_amount, status}'
```

Je ziet `"amount": 900` en `"status": "completed"`.

**Dubbele betaling.** Stuur exact hetzelfde verzoek nog eens, alsof de kassa na een netwerkfout opnieuw probeert. Gebruik dezelfde `Idempotency-Key`:

```bash
curl -s -o /dev/null -w 'HTTP %{http_code}\n' -X POST $E/pos/terminals/$TID/sales "${H[@]}" -H "Idempotency-Key: $K" -d "$SALE"
```

Je krijgt `200` in plaats van `201`: dezelfde verkoop wordt teruggegeven en **niet** opnieuw aangerekend. Het saldo van de bezoeker (§5.1) is maar één keer met € 9 gedaald.

De echte kassa-app gebruikt de roterende QR-code van de bezoeker in plaats van het wallet-id (§8).

### 5.4 Omzet, reconciliatie en rechten

Meld je aan als organisatiebeheerder en vraag de omzet van het evenement op:

```bash
BT=$(curl -s -X POST $API/auth/login -H 'Content-Type: application/json' -d "{\"email\":\"beheerder@zomerklanken.test\",\"password\":\"$PW\",\"device_name\":\"demo\"}" | jq -r .auth.token)
```

```bash
curl -s $E/finance/revenue -H "Authorization: Bearer $BT" -H 'Accept: application/json' | jq '.data | {revenue, by_point_of_sale: [.by_point_of_sale[] | {name, net, vat, deposits}]}'
```

Start een reconciliatie. Die controleert grootboek, wallets, betalingen en offline synchronisatie tegen elkaar:

```bash
curl -s -X POST $API/organizations/$ORG/finance/reconciliations -H "Authorization: Bearer $BT" -H 'Accept: application/json' | jq '.data | {status, discrepancy_count}'
```

Je krijgt `"status": "balanced"`. Een verschil wordt nooit automatisch rechtgezet: het komt in een verschillenregister dat iemand moet afsluiten ([FINANCIAL-CONTROLS.md](../FINANCIAL-CONTROLS.md)).

**Rechten en tenantgrens** via de API:

```bash
curl -s -o /dev/null -w 'medewerker vraagt omzet: HTTP %{http_code}\n' $E/finance/revenue "${H[@]}"
```

```bash
XT=$(curl -s -X POST $API/auth/login -H 'Content-Type: application/json' -d "{\"email\":\"beheerder@stadsfeesten-noord.test\",\"password\":\"$PW\",\"device_name\":\"demo\"}" | jq -r .auth.token); curl -s -o /dev/null -w 'andere organisatie: HTTP %{http_code}\n' $E/finance/revenue -H "Authorization: Bearer $XT" -H 'Accept: application/json'
```

De medewerker krijgt `403`: hij mag verkopen, maar geen omzet zien. De andere organisatie krijgt `404`: ze kan niet eens zien dat het evenement bestaat.

**Reconciliatie van het hele platform** (zoals de nachtelijke taak), in `apps/backend`:

```bash
php artisan eventos:finance:reconcile --fail-on-discrepancies
```

### 5.5 Productieklaar? (optioneel)

```bash
php artisan eventos:launch:check
```

De controle toont wat er op deze demo-opstelling nog ontbreekt voor productie (debugmodus, http, sandbox, enzovoort) en eindigt met "Niet in productie nemen". Zo hoort het voor een demo.

## 6. Laag 3: de offline-simulatie

De simulatie start het echte geheel: de Laravel-backend, een Local Server als apart proces en drie virtuele kassa's. Daartussen zitten proxies die internet en wifi kunnen "doorknippen", en de Local Server wordt hard afgesloten (alsof de stroom uitvalt). Bij elk scenario controleert ze zowel het geld (grootboek en budgetten in de cloud) als wat de kassa toont.

**Dart installeren** (op macOS; Dart zit ook in Flutter, zie §7):

```bash
brew tap dart-lang/dart
```

```bash
brew trust --formula dart-lang/dart/dart
```

```bash
brew install dart
```

`dart-lang/dart` is de officiële tap van het Dart-team. Nieuwere versies van Homebrew vragen om een externe tap uitdrukkelijk te vertrouwen ("Refusing to load formula … from untrusted tap"); `brew trust --formula` vertrouwt alleen deze ene formule. Heb je Flutter al geïnstalleerd (§7), dan zit Dart er al bij en kan je deze stap overslaan.

**Een aparte databank.** De simulatie **wist** haar databank bij elke start. Gebruik dus nooit `eventos`:

```bash
sudo mariadb -e "CREATE DATABASE eventos_sim; GRANT ALL ON eventos_sim.* TO 'eventos'@'localhost'; GRANT ALL ON eventos_sim.* TO 'eventos'@'127.0.0.1';"
```

**Draaien** (de backend uit §4 hoeft niet te draaien):

```bash
cd ~/eventOS/apps/local-server && dart pub get && dart run tool/simulate.dart --backend ../backend --database eventos_sim --quick
```

Na een halve minuut verschijnt "11/11 scenario's geslaagd". Zonder `--quick` draaien alle 12 scenario's, ook het langere over de maximale offline duur. Het leesbare rapport staat in `apps/local-server/build/simulation-report.md`; een voorbeeld staat in [docs/simulations/offline-simulation-report.md](../simulations/offline-simulation-report.md).

Interessant om toe te lichten:

| Scenario | Wat je ziet |
|---|---|
| Internet valt uit | De kassa's verkopen verder binnen het vooraf gereserveerde budget. Na herstel komt alles precies één keer in de cloud |
| Local Server crasht | Niets gaat verloren: de Local Server bewaart elke betaling (SQLite, `synchronous=FULL`) en synchroniseert na een herstart |
| Dubbel versturen | Een betaling die twee keer binnenkomt, wordt maar één keer geboekt |
| Gedeeld budget | Twee kassa's kunnen samen nooit meer uitgeven dan het budget van een wallet |
| Ingetrokken toestel | Een gestolen kassa kan niets meer verkopen |
| Reconciliatie | Cloud en Local Server zijn het tot op de cent eens, zonder verschillen |

## 7. Laag 4: de bezoekersapp

Nodig: [Flutter](https://docs.flutter.dev/get-started/install) (stabiele versie) en voor iOS Xcode met een simulator, voor Android Android Studio met een emulator. Op macOS: `brew install --cask flutter`. De backend uit §4.1 (vensters 1 en 2) moet draaien.

**Xcode en de iOS-simulator klaarzetten** (eenmalig, op macOS). Installeer Xcode uit de App Store en voer daarna uit:

```bash
sudo xcode-select --switch /Applications/Xcode.app/Contents/Developer && sudo xcodebuild -runFirstLaunch
```

```bash
xcodebuild -downloadPlatform iOS
```

Het tweede commando downloadt de iOS-simulator (enkele GB). Installeer ook CocoaPods: het project gebruikt Swift Package Manager, maar een plug-in kan nog terugvallen op CocoaPods.

```bash
brew install cocoapods
```

Controleer met `flutter doctor` dat Xcode gevonden wordt. Meldingen over de Android toolchain mag je negeren als je alleen iOS gebruikt. Een waarschuwing dat `dart` niet uit de Flutter-installatie komt, is onschuldig (je installeerde Dart apart in §6); `brew uninstall dart` haalt ze weg, de Dart van Flutter volstaat ook voor §6.

**iOS-simulator** (de simulator bereikt je Mac als `localhost`). Start eerst de simulator en wacht tot je een iPhone-scherm ziet:

```bash
open "$(xcode-select -p)/Applications/Simulator.app"
```

`flutter devices` moet nu een iPhone-simulator tonen. Is `xcrun simctl list devices available` leeg, dan is het iOS-platform nog niet gedownload (zie hierboven).

```bash
cd ~/eventOS/apps/visitor-app && flutter pub get && flutter run --dart-define=API_BASE_URL=http://localhost:8000/api/v1
```

**Op je eigen iPhone** (een goed alternatief, ook als de Simulator-app op je Mac ontbreekt):

1. Sluit de iPhone met een kabel aan en zet op de iPhone **Instellingen → Privacy en beveiliging → Ontwikkelaarsmodus** aan. Mac en iPhone zitten op hetzelfde wifi-netwerk.
2. Zoek het IP-adres van je Mac met `ipconfig getifaddr en0` (hieronder `<IP>`).
3. Start de API zo dat de iPhone ze bereikt, in plaats van venster 1 (alleen op een vertrouwd netwerk):

   ```bash
   cd ~/eventOS/apps/backend && php artisan serve --host 0.0.0.0 --port 8000
   ```

4. Start de app:

   ```bash
   cd ~/eventOS/apps/visitor-app && flutter run --dart-define=API_BASE_URL=http://<IP>:8000/api/v1
   ```

5. Vraagt Xcode bij de eerste keer om ondertekening, open dan `apps/visitor-app/ios/Runner.xcworkspace` in Xcode. Kies onder **Signing & Capabilities** je eigen Apple ID als **Team** en start opnieuw. Vertrouw de ontwikkelaar daarna op de iPhone via **Instellingen → Algemeen → VPN en apparaatbeheer**.

De sandbox-betaalpagina opent dan ook op `http://<IP>:8000`, dus dat werkt vanzelf.

**Android-emulator** (de emulator bereikt je computer als `10.0.2.2`):

```bash
cd ~/eventOS/apps/visitor-app && flutter pub get && flutter run --dart-define=API_BASE_URL=http://10.0.2.2:8000/api/v1
```

Draaiboek:

1. **Zonder account**: kies *Zomerklanken Festival 2027*. De app kleurt mee met de huisstijl van de organisator en toont **Programma** (favorieten met het hartje), **Nieuws** en **Info**.
2. **Aanmelden** als `bezoeker@eventos.test`. De wallet toont € 32,00 beschikbaar en € 10,00 gereserveerd voor offline.
3. **Opwaarderen**: kies een bedrag, **Verder**, **Naar de betaalpagina**. De sandbox-pagina opent in de browser: klik **Betalen** en kom terug naar de app (of tik **Status controleren**). Het saldo stijgt pas na de bevestiging van de server.
4. **Mijn QR-code → QR-code aanmaken**. De code vernieuwt elke 30 seconden, ook zonder internet. Dit is wat de kassa scant (§8).
5. **Historiek**: elke opwaardering, aankoop en waarborg.
6. **Profiel → Privacy**: *Mijn gegevens* (export) en *Account verwijderen*. Dat laatste wordt geweigerd zolang er saldo op de wallet staat.

## 8. Laag 5: de kassa met echte toestellen (gevorderd)

Dit is de volledige keten zoals op een festival: bezoekersapp → QR-code → kassa-app → Local Server → cloud. Een simulator heeft geen camera, dus de kassa-app draait op een **echte tablet of telefoon**. Die scant de QR-code van de bezoekersapp op het scherm van je computer.

Nodig: laag 3 (Dart) en laag 4 (Flutter), een Android-toestel of iPad op **hetzelfde wifi-netwerk** als je computer, en het lokale IP-adres van je computer. Op macOS vind je dat met `ipconfig getifaddr en0`, bv. `192.168.1.20`. Hieronder staat dat adres als `<IP>`.

1. **Backend bereikbaar maken op het netwerk.** Stop venster 1 en start de API opnieuw met:

   ```bash
   cd ~/eventOS/apps/backend && php artisan serve --host 0.0.0.0 --port 8000
   ```

   Zo kunnen de tablet en de Local Server de API bereiken. Doe dit alleen op een vertrouwd netwerk.

2. **Offline beleid en Local Server registreren.** Gebruik de variabelen `API`, `BT` en `E` uit §5:

   ```bash
   curl -s -X PUT $E/edge/policy -H "Authorization: Bearer $BT" -H 'Content-Type: application/json' -d '{"wallet_allocation_amount":3000,"max_transaction_amount":5000,"max_offline_minutes":240}' | jq .data
   ```

   ```bash
   curl -s -X POST $E/edge/servers -H "Authorization: Bearer $BT" -H 'Content-Type: application/json' -d '{"name":"Demo Local Server"}' | jq -r .data.enrollment_code
   ```

   De code is 15 minuten geldig en werkt maar één keer.

3. **Local Server registreren en starten** (vervang `<CODE>` en `<IP>`):

   ```bash
   cd ~/eventOS/apps/local-server && mkdir -p ~/eventos-local && dart run bin/local_server.dart --data ~/eventos-local enroll --cloud http://127.0.0.1:8000/api/v1/ --code <CODE> --hostname <IP>
   ```

   ```bash
   dart run bin/local_server.dart --data ~/eventos-local serve --bind <IP> --port 8443
   ```

   Laat dit venster open. In een ander venster toont `dart run bin/local_server.dart --data ~/eventos-local status` de modus (`online`) en de offline budgetten.

4. **Bezoekersapp** (§7): maak de QR-code aan (**Mijn QR-code → QR-code aanmaken**). Een wallet krijgt pas een offline budget als ze een actieve QR-code heeft. Na de volgende synchronisatie toont `status` bij `allocations` een budget van € 30.

5. **Kassa-app op de tablet.** Sluit de tablet aan met USB (Android: USB-foutopsporing aan; iPad: vertrouwd in Xcode) en start:

   ```bash
   cd ~/eventOS/apps/pos-app && flutter pub get && flutter run --dart-define=EVENTOS_API=http://<IP>:8000/api/v1/
   ```

   Volg de [kassahandleiding](POS.md) §2–4:
   - **Toestel instellen**: meld je aan als `eventmanager@zomerklanken.test` en kies *Zomerklanken Festival 2027*, de *Hoofdbar* en *Terminal 1*. Het adres van de Local Server is `https://<IP>:8443`. **Registreer** het toestel.
   - Tik op **Lotte Janssens** (de medewerker) en geef PIN `246810` in.
   - Tik een paar producten aan, **Afrekenen**, en scan de QR-code op het scherm van je computer: **BETAALD**.

6. **Internet uitvallen.** Stop venster 1 (de API) met Ctrl-C. Voor de Local Server is de cloud nu weg: de statusbalk van de kassa wordt oranje (**Offline modus**). Verkoop verder: betalingen binnen het budget van € 30 worden goedgekeurd, een grotere aankoop wordt geweigerd ("boven offline limiet"). Start de API opnieuw (stap 1): de kassa wordt weer groen en de teller van niet-gesynchroniseerde betalingen zakt naar 0.

7. **Afsluiten met reconciliatie:**

   ```bash
   dart run bin/local_server.dart --data ~/eventos-local reconcile
   ```

   Daarna kan je ook §5.4 opnieuw draaien: de offline verkopen staan in de omzet, apart als offline.

De Local Server weigert te starten op een publiek IP-adres, en alleen toestellen met een certificaat van de Local Server kunnen ermee praten. Zie de [handleiding Local Server](LOCAL-SERVER.md).

## 9. Problemen

| Symptoom | Oplossing |
|---|---|
| `SQLSTATE[HY000] [1045]` of `[2002]` | Draait MariaDB (`brew services list`)? Bestaan de databank en de gebruiker uit §2? |
| `HTTP 429` of "Too many attempts" bij aanmelden | Bescherming tegen raden: maximaal 5 aanmeldpogingen per minuut per account. Wacht een minuut of wis de teller met `php artisan cache:clear` (in `apps/backend`) |
| Portal: "sessie verlopen" of fout 419 | Open het Portal op `localhost` (niet op een IP-adres) en laat `SESSION_DOMAIN` leeg |
| Portal laadt, maar aanmelden geeft een netwerkfout | Draait venster 1 (`php artisan serve`) op poort 8000? |
| `vite: command not found` of `node_modules missing` | De JavaScript-pakketten zijn (nog) niet geïnstalleerd. Stop het venster, voer `cd ~/eventOS && pnpm install` uit, wacht tot `Done`, en start opnieuw (§4.1) |
| `Port 5173 is already in use` | Er draait nog een oud Portal. Sluit het andere venster of stop het proces |
| `EVENTOS_SNAPSHOT_SIGNING_KEY is not configured` | Het commando `eventos:signing-key` uit §2 is overgeslagen |
| `Demo data is already loaded` | De demodata staat er al. Opnieuw beginnen: §3 |
| De sandbox-betaling blijft op `pending` | De betaalpagina is niet afgerond. Open de `checkout`-URL opnieuw en klik **Betalen** |
| macOS: "Operation not permitted" bij clonen | Clone in je thuismap zonder `sudo` (§1) |
| De Simulator-app ontbreekt (`open` vindt ze niet), maar `flutter run` draait wel op een toestel zonder venster | Gebruik je eigen iPhone (§7, *Op je eigen iPhone*), of herinstalleer Xcode. Start nooit zonder `--dart-define=API_BASE_URL=…`: de standaard is het adres van de Android-emulator |
| `flutter run`: "No supported devices connected" (alleen macOS en Chrome) | Er draait geen simulator of emulator. Start de iOS-simulator met `open "$(xcode-select -p)/Applications/Simulator.app"` (§7) of een Android-emulator, en controleer met `flutter devices`. Voer **niet** `flutter create .` uit |
| Bezoekersapp op Android: geen verbinding | Gebruik `10.0.2.2` in plaats van `localhost` (§7) |
| Kassa-app: "Geen verbinding met de Local Server" | Zitten tablet en computer op hetzelfde wifi? Laat `--hostname` (stap 3) en het adres in de app hetzelfde `<IP>` gebruiken. De macOS-firewall moet poort 8443 en 8000 doorlaten |
| De Local Server krijgt geen budget (`allocations` blijft leeg) | Heeft de bezoeker een actieve QR-code (§8, stap 4)? Heeft de wallet beschikbaar saldo? |

## 10. Bijlage: de backend in Docker

Wil je PHP en MariaDB niet op je computer installeren, dan kan de backend in Docker draaien. Voor het Portal en het Admin heb je nog steeds Node.js en pnpm nodig.

> Deze variant is minder getest dan §2–§8. Een bekende beperking: de ontwikkel-nginx serveert geen geüploade bestanden, zodat logo's van organisatoren niet verschijnen.

```bash
cp apps/backend/.env.example apps/backend/.env
```

Zet in `apps/backend/.env`: `APP_URL=http://localhost:8080`.

```bash
docker compose -f infra/compose/docker-compose.dev.yml build
```

```bash
docker compose -f infra/compose/docker-compose.dev.yml run --rm --no-deps backend php artisan key:generate --show
```

```bash
docker compose -f infra/compose/docker-compose.dev.yml run --rm --no-deps backend php artisan eventos:signing-key
```

Zet de uitvoer van het eerste commando in `APP_KEY=` en de regel `EVENTOS_SNAPSHOT_SIGNING_KEY=…` van het tweede in `apps/backend/.env`. Start daarna:

```bash
docker compose -f infra/compose/docker-compose.dev.yml up -d
```

```bash
docker compose -f infra/compose/docker-compose.dev.yml exec backend php artisan migrate --seed
```

```bash
docker compose -f infra/compose/docker-compose.dev.yml exec backend php artisan eventos:demo
```

Verschillen met de rest van deze handleiding:

- De API draait op **poort 8080**. Start de portals met `EVENTOS_API_URL=http://127.0.0.1:8080 pnpm dev:portal` en `EVENTOS_API_URL=http://127.0.0.1:8080 pnpm dev:admin`. Gebruik in §5 `API=http://localhost:8080/api/v1`.
- Een queue-worker, Redis en Mailpit draaien mee. E-mails bekijk je op http://localhost:8025.
- Artisan-commando's voer je uit met `docker compose -f infra/compose/docker-compose.dev.yml exec backend php artisan …`.
- MariaDB gebruikt poort 3306 op je computer. Draait daar al een MariaDB of MySQL, stop die dan eerst.
