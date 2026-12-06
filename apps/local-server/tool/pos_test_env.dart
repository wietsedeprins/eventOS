// Test environment for the POS app's integration tests (apps/pos-app/integration_test): the
// real backend, a real Local Server process and link-cutting proxies, plus a small control API
// the tests drive over HTTP (also from an Android emulator or iOS simulator).
//
//   dart run tool/pos_test_env.dart --backend ../backend --database eventos_pos_test [--control-port 8790]
//
// Hosts: the app reaches the host as 127.0.0.1 (flutter-tester, iOS simulator) or 10.0.2.2
// (Android emulator); the Local Server certificate carries both. Pass ?host= to /env.
//
// Control API (JSON):
//   GET  /env?host=H        cloud API, Local Server address, manager, staff, wallet count
//   GET  /qr/{i}            the wallet's current rotating QR code
//   GET  /wallet/{i}        the wallet's cloud balance
//   GET  /state             Local Server: mode, unsynced, authorized
//   POST /lan/{mode}        up · down · dropResponses   (POS ⇄ Local Server)
//   POST /internet/{mode}   up · down · dropResponses   (Local Server ⇄ cloud)
//   POST /sync              wait until the Local Server has synced everything
//   GET  /log               the Local Server's output so far (text, for CI diagnostics)
//   POST /shutdown
import 'dart:async';
import 'dart:convert';
import 'dart:io';

import 'package:args/args.dart';

import 'harness.dart';

Future<void> main(List<String> argv) async {
  final args = (ArgParser()
        ..addOption('backend', defaultsTo: '../backend')
        ..addOption('database', defaultsTo: 'eventos_pos_test')
        ..addOption('php', defaultsTo: 'php')
        ..addOption('control-port', defaultsTo: '8790')
        ..addOption('bind', defaultsTo: '0.0.0.0', help: 'Address of the control API (0.0.0.0: reachable from emulators)'))
      .parse(argv);
  final backendDir = Directory(args['backend'] as String).absolute.path;
  final database = args['database'] as String;
  final php = args['php'] as String;
  final env = backendEnvFor(database);
  final work = Directory.systemTemp.createTempSync('eventos-pos-env-');

  stdout.writeln('• migrate:fresh ($database) and test data');
  await run(php, ['artisan', 'migrate:fresh', '--force', '--no-interaction'], cwd: backendDir, env: env);
  final setupJson = await run(php, ['artisan', 'eventos:edge:simulation-setup', '--credits=50000,50000,400', '--devices=0'], cwd: backendDir, env: env);
  final setup = jsonDecode(setupJson.trim().split('\n').last) as Map<String, dynamic>;
  final visitors = [for (final w in setup['wallets'] as List) Visitor(w as Map<String, dynamic>)];

  final cloudPort = await freePort();
  final cloud = Cloud(cloudPort, setup);
  // 0.0.0.0 so an emulator's 10.0.2.2 (the host's loopback) and a device on the LAN can reach it.
  cloud.process =
      await Process.start(php, ['artisan', 'serve', '--host=0.0.0.0', '--port=$cloudPort', '--no-reload'], workingDirectory: backendDir, environment: env);
  await waitForBackend(cloud);

  final internet = Link('internet (Local Server ⇄ cloud)', cloudPort);
  await internet.start();

  stdout.writeln('• compiling and enrolling the Local Server');
  final exe = '${work.path}/eventos-local-server';
  await run(Platform.resolvedExecutable, ['compile', 'exe', 'bin/local_server.dart', '-o', exe]);
  final lsPort = await freePort();
  final ls = LocalServerProcess(exe, '${work.path}/ls', lsPort);
  await run(exe, [
    '--data', ls.dataDir, 'enroll', //
    '--cloud', 'http://127.0.0.1:${internet.port}/api/v1/',
    '--code', setup['server_code'] as String,
    '--hostname', '127.0.0.1', '--hostname', '10.0.2.2', '--hostname', 'localhost',
  ]);
  await ls.start();
  // The Local Server's own output stays in ls.log; say so when it dies (GET /log has the log).
  unawaited(ls.process!.exitCode.then((code) => stdout.writeln('• Local Server exited with code $code — its log:\n${ls.log}')));
  await waitFor('allocations', () => ls.activeAllocations == visitors.length);
  final lan = Link('LAN (POS ⇄ Local Server)', lsPort, requestChunk: 2, bind: InternetAddress.anyIPv4);
  await lan.start();

  final control = await HttpServer.bind(InternetAddress(args['bind'] as String), int.parse(args['control-port'] as String));
  final done = Completer<void>();

  Future<void> shutdown() async {
    if (done.isCompleted) return;
    await ls.stop();
    cloud.process.kill();
    await control.close(force: true);
    work.deleteSync(recursive: true);
    done.complete();
  }

  ProcessSignal.sigint.watch().listen((_) => shutdown());
  ProcessSignal.sigterm.watch().listen((_) => shutdown());

  control.listen((req) async {
    final res = req.response..headers.contentType = ContentType.json;
    Object? body;
    var status = 200;
    try {
      final parts = req.uri.pathSegments;
      final route = '${req.method} ${parts.isEmpty ? '' : parts.first}';
      switch (route) {
        case 'GET env':
          final host = req.uri.queryParameters['host'] ?? '127.0.0.1';
          body = {
            'cloud': 'http://$host:$cloudPort/api/v1/',
            'local_server': 'https://$host:${lan.port}/',
            'manager': setup['manager'],
            'staff': setup['staff'],
            'other_staff': setup['other_staff'],
            'wallets': visitors.length,
            'event': setup['event'],
          };
        case 'GET qr':
          body = {'qr': visitors[int.parse(parts[1])].qr()};
        case 'GET wallet':
          body = await cloud.wallet(visitors[int.parse(parts[1])].wallet);
        case 'GET state':
          body = {'pending': ls.pending, 'authorized': ls.authorized, 'lan': lan.mode, 'internet': internet.mode};
        case 'POST lan':
          lan.set(parts[1]);
          body = {'lan': lan.mode};
        case 'POST internet':
          internet.set(parts[1]);
          body = {'internet': internet.mode};
        case 'POST sync':
          await waitFor('sync', () => ls.pending == 0, timeout: const Duration(seconds: 60));
          body = {'pending': 0};
        case 'GET log':
          res.headers.contentType = ContentType.text;
          res.write(ls.log);
          await res.close();
          return;
        case 'POST shutdown':
          body = {'ok': true};
          Timer(const Duration(milliseconds: 100), shutdown);
        default:
          status = 404;
          body = {'code': 'not_found'};
      }
    } catch (e) {
      status = 500;
      body = {'error': '$e'};
    }
    res.statusCode = status;
    res.write(jsonEncode(body));
    await res.close();
  });

  stdout.writeln('POS test environment ready — control API on port ${control.port}');
  stdout.writeln('READY');
  await done.future;
  exit(0);
}
