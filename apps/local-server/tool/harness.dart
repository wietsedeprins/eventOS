// Shared test harness for the offline simulations (simulate.dart) and the POS app test
// environment (pos_test_env.dart): link-cutting TCP proxies, the backend and the Local Server
// as processes, and virtual visitors with rotating wallet QR codes.
import 'dart:async';
import 'dart:convert';
import 'dart:io';

import 'package:eventos_offline/eventos_offline.dart';
import 'package:sqlite3/sqlite3.dart';

/// Every link started; scenarios reset them to up when they end.
final links = <Link>[];

// A TCP proxy that can cut a link.
class Link {
  Link(this.name, this.targetPort, {this.requestChunk = 1, InternetAddress? bind}) : bind = bind ?? InternetAddress.loopbackIPv4;
  final String name;
  final int targetPort;

  /// Where the proxy listens (loopback by default; any address for emulators and devices).
  final InternetAddress bind;

  /// The client→server chunk after which the far side's answer is lost: 1 for plain HTTP; 2 for
  /// TLS 1.3 (ClientHello, then the client's Finished flight, after which the request follows).
  final int requestChunk;
  late final ServerSocket _server;
  final _open = <Socket>{};

  /// up: forward · down: refuse new connections and kill open ones · dropResponses: forward the
  /// request but never deliver the answer (the far side DID process it).
  String mode = 'up';

  int get port => _server.port;

  Future<void> start() async {
    _server = await ServerSocket.bind(bind, 0);
    links.add(this);
    _server.listen((client) async {
      if (mode == 'down') {
        client.destroy();
        return;
      }
      _open.add(client);
      try {
        final upstream = await Socket.connect(InternetAddress.loopbackIPv4, targetPort);
        _open.add(upstream);
        var sent = 0;
        var cut = false;
        client.listen((data) {
          sent++;
          upstream.add(data);
        }, onDone: () => upstream.destroy(), onError: (_) => upstream.destroy());
        upstream.listen((data) {
          if (mode == 'dropResponses' && sent >= requestChunk) {
            // From here on the client never hears back. The request may still be on its way
            // (TLS 1.3 sends it right after the client's Finished, and a resumed session can put
            // both in one chunk): swallow everything, hang up on the client a moment later and
            // let the far side finish writing into the void.
            if (!cut) {
              cut = true;
              Future<void>.delayed(const Duration(seconds: 1), () {
                client.destroy();
                Future<void>.delayed(const Duration(seconds: 2), upstream.destroy);
              });
            }
          } else {
            client.add(data);
          }
        }, onDone: () => client.destroy(), onError: (_) => client.destroy());
      } catch (e) {
        stdout.writeln('    ⇄ $name: cannot reach port $targetPort: $e');
        client.destroy();
      }
    });
  }

  void set(String newMode) {
    mode = newMode;
    if (newMode == 'down') {
      for (final s in _open) {
        s.destroy();
      }
      _open.clear();
    }
    stdout.writeln('    ⇄ $name: $newMode');
  }
}

// ---------------------------------------------------------------------------------------------
Future<String> run(String exe, List<String> args, {String? cwd, Map<String, String>? env}) async {
  final r = await Process.run(exe, args, workingDirectory: cwd, environment: env);
  if (r.exitCode != 0) throw StateError('$exe ${args.join(' ')} failed (${r.exitCode}):\n${r.stdout}\n${r.stderr}');
  return r.stdout as String;
}

Future<void> waitFor(String what, FutureOr<bool> Function() condition, {Duration timeout = const Duration(seconds: 30)}) async {
  final deadline = DateTime.now().add(timeout);
  while (DateTime.now().isBefore(deadline)) {
    try {
      if (await condition()) return;
    } catch (_) {}
    await Future<void>.delayed(const Duration(milliseconds: 250));
  }
  throw TimeoutException('waiting for: $what');
}

Future<int> freePort() async {
  final s = await ServerSocket.bind(InternetAddress.loopbackIPv4, 0);
  final p = s.port;
  await s.close();
  return p;
}

/// Environment for the backend under test. Cache and queue are pinned to services that need no
/// Redis (CI copies .env.example, which points both at Redis): `database` keeps rate limits
/// consistent across the PHP workers, `sync` runs jobs inline.
Map<String, String> backendEnvFor(String database) => {
      ...Platform.environment,
      'DB_DATABASE': database,
      'APP_ENV': 'local',
      'PHP_CLI_SERVER_WORKERS': '4',
      'LOG_CHANNEL': 'stderr',
      'LOG_LEVEL': 'error',
      'CACHE_STORE': 'database',
      'QUEUE_CONNECTION': 'sync',
    };

/// Waits until the backend answers; on failure the backend's own output explains why.
Future<void> waitForBackend(Cloud cloud) async {
  final output = StringBuffer();
  cloud.process.stdout.transform(utf8.decoder).listen(output.write);
  cloud.process.stderr.transform(utf8.decoder).listen(output.write);
  try {
    await waitFor('backend', () async => (await cloud.organizer('GET', 'edge/policy')).$1 == 200);
  } on TimeoutException {
    final (status, body) = await cloud.organizer('GET', 'edge/policy').catchError((Object e) => (0, <String, dynamic>{'error': '$e'}));
    stderr.writeln('backend did not become ready; last answer: $status ${jsonEncode(body)}');
    stderr.writeln(output.toString().split('\n').reversed.take(40).toList().reversed.join('\n'));
    rethrow;
  }
}

// ---------------------------------------------------------------------------------------------
class Cloud {
  Cloud(this.port, this.setup);
  final int port;
  final Map<String, dynamic> setup;
  late Process process;

  String get org => setup['organization'] as String;
  String get event => setup['event'] as String;

  Future<(int, Map<String, dynamic>)> organizer(String method, String path, [Object? body]) async {
    final client = HttpClient();
    try {
      final req = await client.openUrl(
          method, Uri.parse('http://127.0.0.1:$port/api/v1/organizations/$org/${path.startsWith('finance') ? '' : 'events/$event/'}$path'));
      req.headers.set('Authorization', 'Bearer ${setup['organizer_token']}');
      req.headers.set('Accept', 'application/json');
      if (body != null) {
        req.headers.contentType = ContentType.json;
        req.write(jsonEncode(body));
      }
      final res = await req.close();
      final text = await res.transform(utf8.decoder).join();
      return (res.statusCode, text.isEmpty ? <String, dynamic>{} : jsonDecode(text) as Map<String, dynamic>);
    } finally {
      client.close();
    }
  }

  Future<Map<String, dynamic>> get(String path) async {
    final (status, body) = await organizer('GET', path);
    if (status != 200) throw StateError('GET $path → $status $body');
    return body;
  }

  Future<int> offlineTransactions([String status = '']) async =>
      ((await get('edge/transactions${status.isEmpty ? '' : '?status=$status'}'))['meta'] as Map)['total'] as int;

  Future<Map<String, dynamic>> wallet(String uuid) async => ((await get('wallets/$uuid'))['data'] as Map<String, dynamic>)['balance'] as Map<String, dynamic>;

  Future<String> reconcile() async {
    final (status, body) = await organizer('POST', 'finance/reconciliations');
    if (status != 201) throw StateError('reconcile → $status $body');
    final data = body['data'] as Map<String, dynamic>;
    if (data['status'] != 'balanced') stdout.writeln('    discrepancies: ${jsonEncode(data['discrepancies'])}');
    return data['status'] as String;
  }
}

class LocalServerProcess {
  LocalServerProcess(this.exe, this.dataDir, this.port);
  final String exe;
  final String dataDir;
  final int port;
  Process? process;
  final log = StringBuffer();

  Future<void> start() async {
    final p = await Process.start(exe, ['--data', dataDir, 'serve', '--bind', '127.0.0.1', '--port', '$port', '--sync-interval', '1']);
    process = p;
    final listening = Completer<void>();
    p.stdout.transform(utf8.decoder).listen((line) {
      log.write(line);
      if (line.contains('LISTENING') && !listening.isCompleted) listening.complete();
    });
    p.stderr.transform(utf8.decoder).listen(log.write);
    await listening.future.timeout(const Duration(seconds: 20));
  }

  /// Power cut: SIGKILL, no shutdown handlers.
  Future<void> kill() async {
    process?.kill(ProcessSignal.sigkill);
    await process?.exitCode;
    process = null;
  }

  Future<void> stop() async {
    process?.kill(ProcessSignal.sigterm);
    await process?.exitCode.timeout(const Duration(seconds: 5), onTimeout: () {
      process?.kill(ProcessSignal.sigkill);
      return -1;
    });
    process = null;
  }

  T db<T>(T Function(Database db) body) {
    final db = sqlite3.open('$dataDir/server.db', mode: OpenMode.readOnly);
    try {
      return body(db);
    } finally {
      db.dispose();
    }
  }

  int count(String sql, [List<Object?> args = const []]) => db((d) => d.select(sql, args).first.values.first as int);

  int get pending => count("SELECT COUNT(*) FROM transactions WHERE sync_status = 'pending'");
  int get authorized => count('SELECT COUNT(*) FROM transactions');
  int get activeAllocations => count("SELECT COUNT(*) FROM allocations WHERE status = 'active'");
  String? get configVersion => db((d) {
        final r = d.select('SELECT version FROM config WHERE id = 1');
        return r.isEmpty ? null : r.first['version'] as String;
      });
  int consumedOf(String wallet) => count('SELECT COALESCE(SUM(consumed), 0) FROM allocations WHERE wallet = ?', [wallet]);
}

// ---------------------------------------------------------------------------------------------
class Visitor {
  Visitor(Map<String, dynamic> j)
      : wallet = j['wallet'] as String,
        medium = j['medium'] as String,
        secret = j['secret'] as String,
        credit = j['credit'] as int;
  final String wallet, medium, secret;
  final int credit;

  /// The rotating code the visitor app shows right now.
  String qr() => QrCode.generate(medium, secret, QrCode.step(DateTime.now().millisecondsSinceEpoch ~/ 1000));
}
