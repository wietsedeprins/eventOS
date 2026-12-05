// Load test for concurrent POS payments at one Local Server and the catch-up sync to the cloud
// (Sprint 11, docs/PERFORMANCE.md §4). Uses the REAL stack, like simulate.dart:
//
//   POS devices (concurrent) ──HTTPS/mTLS──▶ Local Server process ──▶ [internet link] ──▶ Laravel + MariaDB
//
// Phase 1 (online): every device pays at the same time; the Local Server forwards to the cloud.
// Phase 2 (offline): the internet is cut; every device keeps paying from the offline budgets.
// Phase 3 (catch-up): the internet returns; we measure how long the backlog takes to sync.
// Afterwards: exactly one cloud transaction per approved payment, and the ledger reconciles.
//
//   dart run tool/load_offline.dart --backend ../backend --database eventos_sim --devices 8 --payments 40
import 'dart:async';
import 'dart:convert';
import 'dart:io';

import 'package:args/args.dart';
import 'package:eventos_offline/eventos_offline.dart';

import 'harness.dart';

const pilsAmount = 350;

Future<void> main(List<String> argv) async {
  final args = (ArgParser()
        ..addOption('backend', defaultsTo: '../backend')
        ..addOption('database', defaultsTo: 'eventos_sim')
        ..addOption('php', defaultsTo: 'php')
        ..addOption('devices', defaultsTo: '8')
        ..addOption('wallets', defaultsTo: '40')
        ..addOption('payments', defaultsTo: '40', help: 'Payments per device per phase')
        ..addOption('report', defaultsTo: 'build/load-report.md'))
      .parse(argv);
  final backendDir = Directory(args['backend'] as String).absolute.path;
  final database = args['database'] as String;
  final php = args['php'] as String;
  final deviceCount = int.parse(args['devices'] as String);
  final walletCount = int.parse(args['wallets'] as String);
  final perDevice = int.parse(args['payments'] as String);
  final env = backendEnvFor(database);
  final work = Directory.systemTemp.createTempSync('eventos-load-');
  final failures = <String>[];
  void check(bool ok, String what) {
    stdout.writeln('  ${ok ? '✔' : '✘'} $what');
    if (!ok) failures.add(what);
  }

  stdout.writeln('• migrate:fresh ($database), $walletCount wallets, $deviceCount devices');
  await run(php, ['artisan', 'migrate:fresh', '--force', '--no-interaction'], cwd: backendDir, env: env);
  final setupJson = await run(
      php, ['artisan', 'eventos:edge:simulation-setup', '--credits=${List.filled(walletCount, 20000).join(',')}', '--devices=$deviceCount'],
      cwd: backendDir, env: env);
  final setup = jsonDecode(setupJson.trim().split('\n').last) as Map<String, dynamic>;
  final visitors = [for (final w in setup['wallets'] as List) Visitor(w as Map<String, dynamic>)];
  final cloudPort = await freePort();
  final cloud = Cloud(cloudPort, setup);
  cloud.process =
      await Process.start(php, ['artisan', 'serve', '--host=127.0.0.1', '--port=$cloudPort', '--no-reload'], workingDirectory: backendDir, environment: env);
  await waitForBackend(cloud);
  final internet = Link('internet', cloudPort);
  await internet.start();

  stdout.writeln('• compiling and enrolling the Local Server');
  final exe = '${work.path}/eventos-local-server';
  await run(Platform.resolvedExecutable, ['compile', 'exe', 'bin/local_server.dart', '-o', exe]);
  final ls = LocalServerProcess(exe, '${work.path}/ls', await freePort());
  final lsUri = Uri.parse('https://127.0.0.1:${ls.port}/');
  final report = StringBuffer('# EventOS – loadtest Local Server en offline sync\n\n'
      'Uitgevoerd op ${DateTime.now().toUtc().toIso8601String()} · $deviceCount POS-toestellen · $walletCount wallets · '
      '$perDevice betalingen per toestel per fase.\n\n| Fase | Betalingen | Goedgekeurd | Doorvoer | p50 | p95 | max |\n|---|---|---|---|---|---|---|\n');

  try {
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
    final devices = (setup['devices'] as List).cast<Map<String, dynamic>>();
    final staff = setup['staff'] as Map<String, dynamic>;
    final pos = <PosClient>[];
    for (final (i, dev) in devices.indexed) {
      final p = await PosClient.enroll(
          dbPath: '${work.path}/pos-$i.db', server: lsUri, code: dev['code'] as String, caPem: dev['ca_certificate'] as String, name: 'Kassa ${i + 1}');
      final r = await p.signIn(staff['user'] as String, staff['pin'] as String);
      if (!r.ok) throw StateError('sign-in: ${r.code}');
      pos.add(p);
    }
    await waitFor('allocations', () => ls.activeAllocations >= walletCount, timeout: const Duration(seconds: 60));
    final item = ((await pos[0].catalog())['products'] as List).cast<Map<String, dynamic>>().firstWhere((p) => p['name'] == 'Pils 25cl');
    final beer = [
      PaymentLine(
          product: item['product'] as String,
          price: item['price'] as String,
          qty: 1,
          unit: item['unit'] as int,
          vat: item['vat'] as String,
          deposit: item['deposit'] as int)
    ];

    var cursor = 0;
    Future<(int, int)> phase(String name) async {
      final latencies = <int>[];
      var approved = 0;
      final watch = Stopwatch()..start();
      await Future.wait([
        for (final p in pos)
          () async {
            for (var i = 0; i < perDevice; i++) {
              final v = visitors[cursor++ % visitors.length];
              final t = Stopwatch()..start();
              final o = await p.pay(qr: v.qr(), lines: beer, amount: pilsAmount);
              latencies.add(t.elapsedMilliseconds);
              if (o.paid) approved++;
            }
          }()
      ]);
      final seconds = watch.elapsedMilliseconds / 1000;
      latencies.sort();
      int pct(double q) => latencies[((latencies.length - 1) * q).round()];
      final total = latencies.length;
      stdout.writeln(
          '  $name: $approved/$total approved, ${(total / seconds).toStringAsFixed(1)}/s, p50 ${pct(.5)} ms, p95 ${pct(.95)} ms, max ${latencies.last} ms');
      report.writeln('| $name | $total | $approved | ${(total / seconds).toStringAsFixed(1)}/s | ${pct(.5)} ms | ${pct(.95)} ms | ${latencies.last} ms |');
      return (approved, pct(.95));
    }

    stdout.writeln('▶ phase 1: online, $deviceCount devices concurrently');
    final (online, onlineP95) = await phase('Online (via Local Server naar cloud)');
    check(online == deviceCount * perDevice, 'every online payment approved');
    check(onlineP95 < 2000, 'p95 online < 2 s ($onlineP95 ms)');
    await waitFor('online sync', () => ls.pending == 0, timeout: const Duration(seconds: 120));

    stdout.writeln('▶ phase 2: internet down');
    internet.set('down');
    await Future<void>.delayed(const Duration(seconds: 3));
    final (offline, offlineP95) = await phase('Offline (lokaal geautoriseerd)');
    check(offline == deviceCount * perDevice, 'every offline payment approved within the budgets');
    check(offlineP95 < 500, 'p95 offline < 500 ms ($offlineP95 ms)');
    check(ls.pending == offline, 'Local Server holds ${ls.pending} unsynced payments');

    stdout.writeln('▶ phase 3: internet back, catch-up sync');
    final syncWatch = Stopwatch()..start();
    internet.set('up');
    await waitFor('catch-up sync', () => ls.pending == 0, timeout: const Duration(minutes: 5));
    final syncSeconds = syncWatch.elapsedMilliseconds / 1000;
    final rate = offline / syncSeconds;
    stdout.writeln('  backlog of $offline synced in ${syncSeconds.toStringAsFixed(1)} s (${rate.toStringAsFixed(1)}/s)');
    report
        .writeln('\n**Inhaalsynchronisatie:** $offline offline betalingen in ${syncSeconds.toStringAsFixed(1)} s (${rate.toStringAsFixed(1)} per seconde).\n');

    final accepted = await cloud.offlineTransactions('accepted');
    check(accepted == online + offline, 'cloud booked exactly one transaction per approved payment ($accepted)');
    final status = await cloud.reconcile();
    check(status == 'balanced', 'reconciliation: $status');
    report.writeln(
        '**Controles:** ${failures.isEmpty ? 'alle geslaagd' : 'MISLUKT: ${failures.join('; ')}'} · cloud-transacties: $accepted · reconciliatie: $status.');
  } catch (e, st) {
    failures.add('$e');
    stderr.writeln('ERROR: $e\n$st\n--- Local Server log ---\n${ls.log}');
  } finally {
    await ls.stop();
    cloud.process.kill();
    for (final l in links) {
      l.set('down');
    }
  }

  File(args['report'] as String)
    ..createSync(recursive: true)
    ..writeAsStringSync(report.toString());
  stdout.writeln(failures.isEmpty ? '\nLOAD TEST PASSED' : '\nLOAD TEST FAILED: ${failures.join('; ')}');
  exit(failures.isEmpty ? 0 : 1);
}
