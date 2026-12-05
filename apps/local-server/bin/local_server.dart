import 'dart:async';
import 'dart:io';

import 'package:args/args.dart';
import 'package:eventos_local_server/local_server.dart';

/// eventos-local-server enroll --cloud https://api.eventos.example/api/v1/ --code XXXX-XXXX-XXXX-XXXX --hostname 192.168.1.10
/// eventos-local-server serve  --bind 192.168.1.10 --port 8443
/// eventos-local-server status | reconcile
Future<void> main(List<String> args) async {
  final parser = ArgParser()
    ..addOption('data', defaultsTo: 'data', help: 'Data directory (SQLite database, keys, certificates)')
    ..addCommand(
        'enroll',
        ArgParser()
          ..addOption('cloud', mandatory: true, help: 'EventOS Cloud API base, e.g. https://api.eventos.example/api/v1/')
          ..addOption('code', mandatory: true)
          ..addMultiOption('hostname', help: 'LAN host name or private IP in the server certificate'))
    ..addCommand(
        'serve',
        ArgParser()
          ..addOption('bind', defaultsTo: '127.0.0.1', help: 'LAN address to listen on (never a public address)')
          ..addOption('port', defaultsTo: '8443')
          ..addOption('sync-interval', defaultsTo: '5', help: 'Seconds between sync rounds'))
    ..addCommand('status')
    ..addCommand('reconcile');
  final parsed = parser.parse(args);
  final data = parsed['data'] as String;
  final command = parsed.command;

  switch (command?.name) {
    case 'enroll':
      final hosts = (command!['hostname'] as List<String>);
      await enroll(
          dataDir: data, cloudUri: Uri.parse(command['cloud'] as String), code: command['code'] as String, hostnames: hosts.isEmpty ? ['127.0.0.1'] : hosts);
      stdout.writeln('Geregistreerd.');
    case 'serve':
      final bind = InternetAddress(command!['bind'] as String);
      if (!isPrivateAddress(bind)) {
        stderr.writeln('Weigering: ${bind.address} is geen privé LAN-adres. De lokale API mag nooit publiek bereikbaar zijn.');
        exit(2);
      }
      final app = LocalServerApp.open(data,
          syncInterval: Duration(seconds: int.parse(command['sync-interval'] as String)),
          log: (m) => stdout.writeln('[${DateTime.now().toIso8601String()}] $m'));
      await app.start(bind, int.parse(command['port'] as String));
      stdout.writeln('LISTENING ${bind.address}:${app.api.port}');
      final stop = Completer<void>();
      for (final signal in [ProcessSignal.sigint, ProcessSignal.sigterm]) {
        signal.watch().listen((_) {
          if (!stop.isCompleted) stop.complete();
        });
      }
      await stop.future;
      await app.stop();
    case 'status':
      final app = LocalServerApp.open(data);
      stdout.writeln(LocalServerApp.pretty(app.status()));
      app.store.close();
    case 'reconcile':
      final app = LocalServerApp.open(data);
      await app.sync.push();
      stdout.writeln(LocalServerApp.pretty(await app.sync.reconcile()));
      app.store.close();
    default:
      stdout.writeln(parser.usage);
      exit(64);
  }
}
