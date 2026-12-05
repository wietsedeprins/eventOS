// Automated simulations of the offline architecture (Sprint 6) against the REAL stack:
//
//   virtual POS devices ──HTTPS/mTLS──▶ [LAN proxy] ──▶ Local Server process (SQLite)
//                                                         │
//                                                         └──HTTP──▶ [internet proxy] ──▶ Laravel backend (MariaDB)
//
// The two proxies cut the LAN and the internet on demand (refuse connections, or let a request
// through and drop its response). The Local Server runs as its own process and is killed with
// SIGKILL and restarted. Every scenario asserts both the money (cloud ledger, allocations) and
// the visible outcome at the POS.
//
//   dart run tool/simulate.dart --backend ../backend --database eventos_sim [--quick] [--report build/simulation-report.md]
//
// The backend must be able to reach the database (its .env, overridden by DB_DATABASE).
import 'dart:async';
import 'dart:convert';
import 'dart:io';

import 'package:args/args.dart';
import 'package:eventos_offline/eventos_offline.dart';
import 'package:sqlite3/sqlite3.dart';

import 'harness.dart';

late final String backendDir;
late final String database;
late final Directory work;
final results = <Scenario>[];

class Scenario {
  Scenario(this.title, this.description);
  final String title;
  final String description;
  final checks = <(bool, String)>[];
  final notes = <String>[];
  Duration duration = Duration.zero;
  Object? error;

  bool get passed => error == null && checks.every((c) => c.$1);

  void check(bool ok, String what) {
    checks.add((ok, what));
    stdout.writeln('    ${ok ? '✔' : '✘'} $what');
  }

  void note(String text) {
    notes.add(text);
    stdout.writeln('    · $text');
  }
}

Future<void> scenario(String title, String description, Future<void> Function(Scenario s) body) async {
  final s = Scenario(title, description);
  results.add(s);
  stdout.writeln('\n▶ $title');
  final watch = Stopwatch()..start();
  try {
    await body(s);
  } catch (e, st) {
    s.error = e;
    stdout.writeln('    ✘ ERROR: $e\n$st');
  } finally {
    // A failed scenario must not leave a link cut for the next one.
    for (final link in links) {
      if (link.mode != 'up') link.set('up');
    }
  }
  s.duration = watch.elapsed;
}

Map<String, String> get backendEnv => backendEnvFor(database);

// ---------------------------------------------------------------------------------------------
late List<PaymentLine> pils; // 1× Pils 25cl: 300 + 50 deposit
const pilsAmount = 350;

List<PaymentLine> beers(int n) =>
    [PaymentLine(product: pils.first.product, price: pils.first.price, qty: n, unit: pils.first.unit, vat: pils.first.vat, deposit: pils.first.deposit)];

// ---------------------------------------------------------------------------------------------
Future<void> main(List<String> argv) async {
  final args = (ArgParser()
        ..addOption('backend', defaultsTo: '../backend')
        ..addOption('database', defaultsTo: 'eventos_sim')
        ..addOption('php', defaultsTo: 'php')
        ..addOption('report', defaultsTo: 'build/simulation-report.md')
        ..addFlag('quick', help: 'Skip the scenario that waits for the offline time limit (~70 s)'))
      .parse(argv);
  backendDir = Directory(args['backend'] as String).absolute.path;
  database = args['database'] as String;
  final php = args['php'] as String;
  work = Directory.systemTemp.createTempSync('eventos-sim-');
  final started = DateTime.now();
  stdout.writeln('EventOS offline simulations — work dir ${work.path}');

  // --- Cloud ----------------------------------------------------------------------------------
  stdout.writeln('• migrate:fresh ($database) and simulation data');
  await run(php, ['artisan', 'migrate:fresh', '--force', '--no-interaction'], cwd: backendDir, env: backendEnv);
  final setupJson =
      await run(php, ['artisan', 'eventos:edge:simulation-setup', '--credits=20000,20000,20000,1000', '--devices=3'], cwd: backendDir, env: backendEnv);
  final setup = jsonDecode(setupJson.trim().split('\n').last) as Map<String, dynamic>;
  final visitors = [for (final w in setup['wallets'] as List) Visitor(w as Map<String, dynamic>)];
  final cloudPort = await freePort();
  final cloud = Cloud(cloudPort, setup);
  cloud.process = await Process.start(php, ['artisan', 'serve', '--host=127.0.0.1', '--port=$cloudPort', '--no-reload'],
      workingDirectory: backendDir, environment: backendEnv);
  cloud.process.stdout.drain<void>();
  cloud.process.stderr.drain<void>();
  await waitFor('backend', () async => (await cloud.organizer('GET', 'edge/policy')).$1 == 200);

  final internet = Link('internet (Local Server ⇄ cloud)', cloudPort);
  await internet.start();

  // --- Local Server -----------------------------------------------------------------------------
  stdout.writeln('• compiling the Local Server');
  final exe = '${work.path}/eventos-local-server';
  await run(Platform.resolvedExecutable, ['compile', 'exe', 'bin/local_server.dart', '-o', exe]);
  final lsPort = await freePort();
  final ls = LocalServerProcess(exe, '${work.path}/ls', lsPort);
  final lan = Link('LAN (POS ⇄ Local Server)', lsPort, requestChunk: 2);
  await lan.start();
  final lsUri = Uri.parse('https://127.0.0.1:${lan.port}/');

  final pos = <PosClient>[];
  final devices = (setup['devices'] as List).cast<Map<String, dynamic>>();
  final a = visitors[0], b = visitors[1], c = visitors[2], d = visitors[3];

  try {
    await scenario('0. Registratie en configuratie (online)',
        'Local Server registreert zich met een eenmalige code en CSR, ontvangt een servercertificaat van de site-CA, de getekende configuratie (catalogus) en vooraf gereserveerde offline budgetten. Drie POS-toestellen registreren zich via de Local Server (mTLS-clientcertificaat); een kassier meldt zich aan met de kassa-PIN, die de Local Server ook offline controleert.',
        (s) async {
      await run(exe, [
        '--data',
        ls.dataDir,
        'enroll',
        '--cloud',
        'http://127.0.0.1:${internet.port}/api/v1/',
        '--code',
        setup['server_code'] as String,
        '--hostname',
        '127.0.0.1'
      ]);
      await ls.start();
      for (final (i, dev) in devices.indexed) {
        pos.add(await PosClient.enroll(
            dbPath: '${work.path}/pos-$i.db', server: lsUri, code: dev['code'] as String, caPem: dev['ca_certificate'] as String, name: 'Kassa ${i + 1}'));
      }
      s.check(pos.length == 3, '3 POS-toestellen geregistreerd met een clientcertificaat van de site-CA');
      // Sprint 7: no sale without a signed-in cashier; the local server verifies the kassa-PIN.
      final staff = setup['staff'] as Map<String, dynamic>, other = setup['other_staff'] as Map<String, dynamic>;
      final unsigned = await pos[0].pay(qr: a.qr(), lines: const [], amount: 1);
      s.check(unsigned.code == DeclineCode.staffNotSignedIn, 'zonder aangemelde kassier geen verkoop (${unsigned.code})');
      final names = await pos[0].staffList();
      s.check(names.any((n) => n['user'] == staff['user']) && !names.any((n) => n['user'] == other['user']),
          'kassa toont enkel medewerkers met rechten op dit verkooppunt (${names.length})');
      final wrong = await pos[0].signIn(staff['user'] as String, '417263');
      s.check(!wrong.ok && wrong.code == DeclineCode.invalidPin, 'foute kassa-PIN geweigerd (${wrong.code}, nog ${wrong.attemptsLeft} pogingen)');
      final foreign = await pos[0].signIn(other['user'] as String, other['pin'] as String);
      s.check(!foreign.ok, 'medewerker van een ander verkooppunt kan niet aanmelden (${foreign.code})');
      for (final p in pos) {
        final r = await p.signIn(staff['user'] as String, staff['pin'] as String);
        if (!r.ok) throw StateError('sign-in: ${r.code}');
      }
      s.check(pos.every((p) => p.staff?.staff == staff['user']), 'kassier aangemeld op de 3 toestellen met de kassa-PIN');
      await waitFor('allocations', () => ls.activeAllocations == 4);
      s.check(ls.activeAllocations == 4, 'Local Server ontving 4 getekende allocaties (Ed25519 geverifieerd)');
      final balance = await cloud.wallet(a.wallet);
      s.check(
          balance['available'] == 5000 && balance['reserved_offline'] == 15000, 'cloud: wallet A € 150 gereserveerd (2100 → 2110), € 50 blijft beschikbaar');
      final catalog = await pos[0].catalog();
      final item = (catalog['products'] as List).cast<Map<String, dynamic>>().firstWhere((p) => p['name'] == 'Pils 25cl');
      pils = [
        PaymentLine(
            product: item['product'] as String,
            price: item['price'] as String,
            qty: 1,
            unit: item['unit'] as int,
            vat: item['vat'] as String,
            deposit: item['deposit'] as int)
      ];
      s.check(item['unit'] == 300 && item['deposit'] == 50, 'POS ontvangt de catalogus uit de getekende configuratie');
      final ok = await pos[0].pay(qr: a.qr(), lines: beers(1), amount: pilsAmount);
      s.check(ok.paid, 'online walletbetaling via de Local Server goedgekeurd');
      await waitFor('sync', () => ls.pending == 0);
      s.check(await cloud.offlineTransactions('accepted') == 1, 'cloud boekte de betaling (D 2110 / C 4000+2400+2200)');
    });

    await scenario('1. DEMO — Internet valt uit',
        'De internetverbinding van de Local Server valt weg. Betalingen die binnen het vooraf gereserveerde budget vallen, worden lokaal geautoriseerd, getekend en in het lokale grootboek bewaard; na herstel worden ze gesynchroniseerd en gereconcilieerd.',
        (s) async {
      internet.set('down');
      final ca = devices.first['ca_certificate'] as String;
      await waitFor('Local Server notices the outage', () async => (await _health(lsUri, ca))['mode'] == 'offline');
      s.check(true, 'Local Server detecteert de storing (mode: offline)');
      final before = await cloud.offlineTransactions();
      final outcomes = <PaymentOutcome>[];
      for (var i = 0; i < 4; i++) {
        outcomes.add(await pos[0].pay(qr: a.qr(), lines: beers(2), amount: 2 * pilsAmount));
        outcomes.add(await pos[1].pay(qr: b.qr(), lines: beers(1), amount: pilsAmount));
      }
      s.check(outcomes.every((o) => o.paid), '8 walletbetalingen goedgekeurd ZONDER internet (getekende autorisatie geverifieerd door de POS)');
      s.check(ls.pending == 8, 'Local Server bewaart 8 niet-gesynchroniseerde transacties (hash-chain, ES256)');
      s.check(await cloud.offlineTransactions() == before, 'cloud heeft ze nog niet ontvangen');
      s.check(ls.consumedOf(a.wallet) == 350 + 4 * 700, 'budget van wallet A lokaal afgeboekt (€ 31,50)');
      s.check((await _health(lsUri, ca))['mode'] == 'offline', 'Local Server nog steeds offline tijdens deze betalingen');

      internet.set('up');
      await waitFor('sync after outage', () => ls.pending == 0);
      s.check(ls.pending == 0, 'na herstel: alles gesynchroniseerd');
      s.check(await cloud.offlineTransactions('accepted') == before + 8, 'cloud boekte exact 8 extra verkopen (geen dubbels)');
      final balance = await cloud.wallet(a.wallet);
      s.check(balance['available'] + balance['reserved_offline'] == 20000 - 3150 && balance['reserved_offline'] <= 15000,
          'cloud: wallet A € 200 − € 31,50 besteed; offline gereserveerd ≤ € 150 (na verbruik aangevuld)');
      s.check(await cloud.reconcile() == 'balanced', 'cloud-reconciliatie: balanced');
    });

    await scenario('2. Local Server valt uit (stroomonderbreking)',
        'SIGKILL tijdens de werking, zonder internet. Al geautoriseerde betalingen staan op schijf (SQLite WAL, synchronous=FULL). POS-betalingen tijdens de uitval worden NIET goedgekeurd; na herstart werkt alles verder.',
        (s) async {
      internet.set('down');
      final r1 = await pos[0].pay(qr: a.qr(), lines: beers(1), amount: pilsAmount);
      final authorizedBefore = ls.authorized;
      await ls.kill();
      s.check(r1.paid, 'betaling vóór de crash goedgekeurd');
      final during = await pos[1].pay(qr: b.qr(), lines: beers(1), amount: pilsAmount);
      s.check(!during.paid && during.status == PaymentStatus.unknown, 'tijdens de uitval: NIET betaald (status onbekend, geen fallback)');
      final abandoned = await pos[1].abandonPending();
      s.check(abandoned.single.status == PaymentStatus.unknown, 'afbreken kan pas wanneer de Local Server terug is');
      await ls.start();
      s.check(ls.authorized == authorizedBefore, 'na herstart: alle $authorizedBefore autorisaties nog aanwezig');
      final resolved = await pos[1].abandonPending();
      s.check(resolved.single.code == 'abandoned', 'de onderbroken aanvraag werd nooit ontvangen → afgebroken, NIET aangerekend');
      final after = await pos[1].pay(qr: b.qr(), lines: beers(1), amount: pilsAmount);
      s.check(after.paid, 'nieuwe betaling na herstart goedgekeurd');
      internet.set('up');
      await waitFor('sync', () => ls.pending == 0);
      s.check(await cloud.reconcile() == 'balanced', 'cloud-reconciliatie: balanced');
    });

    await scenario('3. POS verliest verbinding',
        '(a) LAN valt weg: de POS krijgt geen antwoord en toont NIET betaald. (b) Het verzoek komt aan maar het antwoord gaat verloren: opnieuw proberen met dezelfde tx levert dezelfde autorisatie op, één keer aangerekend.',
        (s) async {
      lan.set('down');
      final lost = await pos[0].pay(qr: a.qr(), lines: beers(1), amount: pilsAmount);
      s.check(lost.status == PaymentStatus.unknown && !lost.paid, '(a) geen verbinding: NIET betaald, geen offline fallback op de POS');
      final blocked = await pos[0].pay(qr: c.qr(), lines: beers(1), amount: pilsAmount);
      s.check(blocked.code == 'unresolved_payment', '(a) geen nieuwe betaling zolang de vorige onbeslist is');
      lan.set('up');
      final abandoned = await pos[0].abandonPending();
      s.check(abandoned.single.code == 'abandoned', '(a) klant vertrokken → afgebroken, NIET aangerekend');

      final consumedBefore = ls.consumedOf(a.wallet);
      lan.set('dropResponses');
      final dropped = await pos[0].pay(qr: a.qr(), lines: beers(1), amount: pilsAmount);
      lan.set('up');
      s.check(dropped.status == PaymentStatus.unknown, '(b) antwoord verloren: POS toont status onbekend');
      s.check(ls.consumedOf(a.wallet) == consumedBefore + pilsAmount, '(b) Local Server had de betaling wel geautoriseerd');
      final retried = await pos[0].retryPending();
      s.check(retried.single.paid && retried.single.replay && retried.single.tx == dropped.tx, '(b) opnieuw proberen: dezelfde getekende autorisatie (replay)');
      s.check(ls.consumedOf(a.wallet) == consumedBefore + pilsAmount, '(b) slechts één keer afgeboekt');
    });

    await scenario('4. POS wordt opnieuw opgestart',
        'Een POS-toestel herstart midden in een betaling. De outbox en de toestelketen (seq, prev) staan in SQLite: na de herstart wordt de openstaande betaling afgehandeld en loopt de keten verder.',
        (s) async {
      final seqBefore = pos[1].seq;
      lan.set('dropResponses');
      final pending = await pos[1].pay(qr: b.qr(), lines: beers(1), amount: pilsAmount);
      lan.set('up');
      pos[1].close();
      pos[1] = PosClient.open('${work.path}/pos-1.db');
      s.check(pos[1].pendingCount == 1, 'na herstart staat de onbesliste betaling nog in de outbox');
      final retried = await pos[1].retryPending();
      s.check(retried.single.paid && retried.single.tx == pending.tx, 'afgehandeld met dezelfde tx');
      final next = await pos[1].pay(qr: b.qr(), lines: beers(1), amount: pilsAmount);
      s.check(next.paid && pos[1].seq == seqBefore + 2, 'toestelketen loopt door (seq $seqBefore → ${pos[1].seq})');
    });

    await scenario('5. Transactie wordt tweemaal verzonden',
        'Exact hetzelfde getekende verzoek wordt opnieuw ingediend (en een andere inhoud met een gebruikte tx-uuid). Idempotentie op de Local Server én op de cloud.',
        (s) async {
      final paid = await pos[2].pay(qr: c.qr(), lines: beers(1), amount: pilsAmount);
      final row = sqlite3.open('${work.path}/pos-2.db', mode: OpenMode.readOnly);
      final out = row.select('SELECT payload, signature FROM outbox WHERE tx = ?', [paid.tx]).first;
      final keyPem = row.select("SELECT value FROM state WHERE key = 'key'").first['value'] as String;
      final certPem = row.select("SELECT value FROM state WHERE key = 'certificate'").first['value'] as String;
      final caPem = row.select("SELECT value FROM state WHERE key = 'ca'").first['value'] as String;
      row.dispose();
      final consumed = ls.consumedOf(c.wallet);
      final again = await _rawPost(lsUri, caPem, certPem, keyPem, {'payload': out['payload'], 'signature': out['signature']});
      s.check(again.$1 == 200 && ((again.$2['data'] as Map)['replay'] == true), 'Local Server: zelfde verzoek → zelfde autorisatie (replay)');
      final tampered = (out['payload'] as String).replaceFirst('"qty":1', '"qty":2').replaceFirst('"amount":350', '"amount":700');
      final reused = await _rawPost(lsUri, caPem, certPem, keyPem, {'payload': tampered, 'signature': Es256.fromPem(keyPem).sign(tampered)});
      s.check(reused.$1 == 409 && reused.$2['code'] == 'tx_reused', 'Local Server: andere inhoud met dezelfde tx → geweigerd (tx_reused)');
      s.check(ls.consumedOf(c.wallet) == consumed, 'niets extra afgeboekt');
      await waitFor('sync', () => ls.pending == 0);
      final accepted = await cloud.offlineTransactions('accepted');
      s.check(accepted == ls.authorized, 'cloud: elke transactie exact één keer ($accepted)');
    });

    await scenario('6. Synchronisatie wordt onderbroken',
        'De cloud verwerkt een sync-batch maar het antwoord bereikt de Local Server niet. De Local Server stuurt dezelfde batch (zelfde batch_uuid en records) opnieuw; de cloud geeft het opgeslagen resultaat terug.',
        (s) async {
      internet.set('down');
      for (var i = 0; i < 3; i++) {
        await pos[0].pay(qr: a.qr(), lines: beers(1), amount: pilsAmount);
      }
      final before = await cloud.offlineTransactions();
      internet.set('dropResponses');
      await waitFor('cloud received the batch', () async => await cloud.offlineTransactions() == before + 3);
      await Future<void>.delayed(const Duration(seconds: 2));
      s.check(ls.pending == 3, 'cloud boekte de batch, maar de Local Server kreeg geen bevestiging');
      final openBatches = ls.count("SELECT COUNT(*) FROM batches WHERE status = 'open'");
      s.check(openBatches == 1, 'batch blijft open met dezelfde uuid');
      internet.set('up');
      await waitFor('resend', () => ls.pending == 0);
      s.check(await cloud.offlineTransactions() == before + 3, 'na herzending: nog steeds exact 3 (geen dubbele boekingen)');
      s.check(await cloud.reconcile() == 'balanced', 'cloud-reconciliatie: balanced');
    });

    await scenario('7. Twee terminals gebruiken hetzelfde offline budget',
        'Wallet D heeft € 10 offline budget. Drie terminals rekenen tegelijk € 3,50 af: de Local Server serialiseert (SQLite BEGIN IMMEDIATE) — exact twee worden goedgekeurd, de derde geweigerd.',
        (s) async {
      final outcomes = await Future.wait([for (final p in pos) p.pay(qr: d.qr(), lines: beers(1), amount: pilsAmount)]);
      final approved = outcomes.where((o) => o.paid).length;
      s.check(approved == 2, 'exact 2 van 3 goedgekeurd');
      s.check(outcomes.where((o) => o.code == DeclineCode.insufficientOfflineBudget).length == 1, 'de derde: insufficient_offline_budget');
      s.check(ls.consumedOf(d.wallet) == 700, 'lokaal verbruikt: 700 van 1000');
      final over = await pos[0].pay(qr: d.qr(), lines: beers(1), amount: pilsAmount);
      s.check(!over.paid, 'nog een betaling: geweigerd (300 < 350)');
      await waitFor('sync', () => ls.pending == 0);
      final balance = await cloud.wallet(d.wallet);
      s.check(balance['reserved_offline'] == 300 && balance['available'] == 0, 'cloud: wallet D 300 gereserveerd, nooit negatief');
    });

    await scenario('8. Ingetrokken POS-toestel',
        'De organisator trekt een toestel in. Na de configuratie-update weigert de Local Server dat toestel (certificaat blijft technisch geldig, maar de fingerprint is niet langer actief).',
        (s) async {
      final version = ls.configVersion;
      final (status, _) = await cloud.organizer('POST', 'edge/devices/${pos[2].deviceUuid}/revoke');
      s.check(status == 200, 'organisator trekt Kassa 3 in');
      await waitFor('config update', () => ls.configVersion != version);
      final refused = await pos[2].pay(qr: c.qr(), lines: beers(1), amount: pilsAmount);
      s.check(!refused.paid && refused.code == DeclineCode.deviceRevoked, 'betaling van het ingetrokken toestel geweigerd');
    });

    if (!(args['quick'] as bool)) {
      await scenario('9. Tijdslimiet zonder cloudcontact',
          'Beleid: max. 1 minuut zonder cloudcontact. Na die tijd weigert de Local Server elke walletbetaling (geen onbeperkte offline periode); na herstel gaat het verder.',
          (s) async {
        final version = ls.configVersion;
        await cloud.organizer('PUT', 'edge/policy', {'max_offline_minutes': 1});
        await waitFor('policy', () => ls.configVersion != version);
        internet.set('down');
        final early = await pos[0].pay(qr: a.qr(), lines: beers(1), amount: pilsAmount);
        s.check(early.paid, 'kort na de storing: nog goedgekeurd');
        stdout.writeln('    … 62 s wachten');
        await Future<void>.delayed(const Duration(seconds: 62));
        final late = await pos[0].pay(qr: a.qr(), lines: beers(1), amount: pilsAmount);
        s.check(!late.paid && late.code == DeclineCode.offlineTooLong, 'na 1 minuut: geweigerd (offline_too_long)');
        internet.set('up');
        await waitFor('contact', () => ls.pending == 0);
        final resumed = await pos[0].pay(qr: a.qr(), lines: beers(1), amount: pilsAmount);
        s.check(resumed.paid, 'na herstel: opnieuw goedgekeurd');
        await cloud.organizer('PUT', 'edge/policy', {'max_offline_minutes': 240});
      });
    }

    await scenario('10. Terugroepen en afrekenen van een budget',
        'De organisator roept het offline budget van wallet A terug. De Local Server bevriest het, meldt het exacte verbruik en de cloud geeft enkel het ongebruikte deel terug aan de wallet.',
        (s) async {
      await waitFor('sync', () => ls.pending == 0);
      final allocation = ls.db((db) => db.select("SELECT uuid, consumed FROM allocations WHERE wallet = ? AND status = 'active'", [a.wallet]).first);
      final (status, _) = await cloud.organizer('POST', 'edge/allocations/${allocation['uuid']}/recall');
      s.check(status == 200, 'organisator roept het budget terug');
      await waitFor('settled', () => ls.count("SELECT COUNT(*) FROM allocations WHERE uuid = ? AND status = 'settled'", [allocation['uuid']]) == 1);
      final refused = await pos[0].pay(qr: a.qr(), lines: beers(1), amount: pilsAmount);
      s.check(!refused.paid, 'geen betalingen meer op het teruggeroepen budget');
      final consumed = allocation['consumed'] as int;
      await waitFor('cloud settlement', () async => (await cloud.wallet(a.wallet))['reserved_offline'] == 0);
      final balance = await cloud.wallet(a.wallet);
      s.note('verbruikt: $consumed; terug naar beschikbaar: ${15000 - consumed}; cloud: ${jsonEncode(balance)}');
      s.check(
          balance['available'] == a.credit - consumed && balance['reserved_offline'] == 0, 'cloud: beschikbaar = € 200 − verbruik, niets meer gereserveerd');
    });

    await scenario('11. Reconciliatie',
        'Lokaal grootboek ⇄ cloud: per allocatie het verbruik en aantal transacties, de kop van de getekende keten, en de volledige cloud-reconciliatie (incl. de nieuwe controle offline_allocations).',
        (s) async {
      await waitFor('sync', () => ls.pending == 0);
      final report = jsonDecode(await run(exe, ['--data', ls.dataDir, 'reconcile'])) as Map<String, dynamic>;
      s.check((report['differences'] as List).isEmpty, 'geen verschillen per allocatie (${report['allocations_checked']} gecontroleerd)');
      s.check(report['chain_head_matches'] == true, 'kop van de keten identiek (seq ${report['local_server_seq']})');
      s.check(await cloud.reconcile() == 'balanced', 'cloud-reconciliatie: balanced');
      final status = (await cloud.get('edge/status'))['data'] as Map<String, dynamic>;
      s.note('cloud: ${jsonEncode(status['transactions'])}; gemarkeerd voor controle: ${status['flagged_transactions']}');
      s.check(status['flagged_transactions'] == 0, 'geen ketenbreuken of tijdsafwijkingen gemarkeerd');
      // Sprint 8: central synchronization status.
      final sync = (await cloud.get('edge/sync-status'))['data'] as Map<String, dynamic>;
      final server = (sync['servers'] as List).first as Map<String, dynamic>;
      s.note('sync-status: ${server['state']}; cloud seq ${server['cloud_server_seq']}, lokaal ${server['local_server_seq']}; '
          'batches ${jsonEncode(server['batches'])}');
      s.check(server['state'] == 'in_sync' && (server['gaps'] as List).isEmpty, 'synchronisatiestatus: in_sync, geen ontbrekende records');
      s.check(sync['totals']['open_quarantine'] == 0, 'niets in quarantaine');
    });
  } finally {
    await ls.stop();
    cloud.process.kill();
    for (final p in pos) {
      try {
        p.close();
      } catch (_) {}
    }
  }

  // --- Report -----------------------------------------------------------------------------------
  final passed = results.where((r) => r.passed).length;
  final out = StringBuffer()
    ..writeln('# EventOS offline simulaties')
    ..writeln()
    ..writeln('Uitgevoerd op ${started.toUtc().toIso8601String()} — **$passed/${results.length} scenario\'s geslaagd**, '
        '${results.fold<int>(0, (n, r) => n + r.checks.length)} controles.')
    ..writeln()
    ..writeln('Echte componenten: Laravel-backend (MariaDB `$database`), Local Server als apart proces (SQLite, HTTPS met mTLS), '
        'drie POS-clients (eigen SQLite, P-256-sleutels). Internet- en LAN-storingen via TCP-proxies; crash via SIGKILL.')
    ..writeln();
  for (final r in results) {
    out
      ..writeln('## ${r.passed ? '✅' : '❌'} ${r.title}')
      ..writeln()
      ..writeln('${r.description} _(${(r.duration.inMilliseconds / 1000).toStringAsFixed(1)} s)_')
      ..writeln();
    for (final c in r.checks) {
      out.writeln('- ${c.$1 ? '✔' : '✘'} ${c.$2}');
    }
    for (final n in r.notes) {
      out.writeln('- ℹ $n');
    }
    if (r.error != null) out.writeln('- ✘ fout: `${r.error}`');
    out.writeln();
  }
  final report = File(args['report'] as String)..createSync(recursive: true);
  report.writeAsStringSync(out.toString());
  stdout.writeln('\n$passed/${results.length} scenario\'s geslaagd — rapport: ${report.path}');
  if (passed != results.length) {
    stdout.writeln('--- Local Server log ---\n${ls.log}');
    exit(1);
  }
  work.deleteSync(recursive: true);
  exit(0);
}

Future<Map<String, dynamic>> _health(Uri ls, String caPem) async {
  final client = HttpClient(context: SecurityContext(withTrustedRoots: false)..setTrustedCertificatesBytes(utf8.encode(caPem)));
  try {
    final res = await (await client.getUrl(ls.resolve('/v1/health'))).close();
    return jsonDecode(await res.transform(utf8.decoder).join()) as Map<String, dynamic>;
  } finally {
    client.close(force: true);
  }
}

Future<(int, Map<String, dynamic>)> _rawPost(Uri ls, String caPem, String certPem, String keyPem, Object body) async {
  final ctx = SecurityContext(withTrustedRoots: false)
    ..setTrustedCertificatesBytes(utf8.encode(caPem))
    ..useCertificateChainBytes(utf8.encode(certPem))
    ..usePrivateKeyBytes(utf8.encode(keyPem));
  final client = HttpClient(context: ctx);
  try {
    final req = await client.postUrl(ls.resolve('/v1/payments'));
    req.headers.contentType = ContentType.json;
    req.write(jsonEncode(body));
    final res = await req.close();
    return (res.statusCode, jsonDecode(await res.transform(utf8.decoder).join()) as Map<String, dynamic>);
  } finally {
    client.close(force: true);
  }
}
