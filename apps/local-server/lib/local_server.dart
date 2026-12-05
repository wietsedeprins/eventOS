/// EventOS Local Server: offline wallet payments on the event LAN (docs/OFFLINE-PROTOCOL.md).
library;

import 'dart:convert';
import 'dart:io';

import 'package:eventos_offline/eventos_offline.dart';

import 'src/api.dart';
import 'src/authorizer.dart';
import 'src/cloud.dart';
import 'src/config.dart';
import 'src/store.dart';
import 'src/sync.dart';

export 'src/api.dart';
export 'src/authorizer.dart';
export 'src/cloud.dart';
export 'src/config.dart';
export 'src/net.dart';
export 'src/staff.dart';
export 'src/store.dart';
export 'src/sync.dart';

/// Enrollment: own P-256 key + CSR, exchanged with the organizer's one-time code for a server
/// certificate (site CA), an API token and the pinned platform key.
Future<void> enroll({required String dataDir, required Uri cloudUri, required String code, required List<String> hostnames}) async {
  Directory(dataDir).createSync(recursive: true);
  final store = Store.open('$dataDir/server.db');
  try {
    if (store.meta('server') != null) throw StateError('Deze Local Server is al geregistreerd.');
    final key = Es256.generate();
    final cloud = CloudClient(cloudUri);
    final data =
        (await cloud.post('edge/enroll', {'code': code, 'csr': key.csr('eventos-local-server'), 'hostnames': hostnames, 'software_version': '0.6.0'}))['data']
            as Map<String, dynamic>;
    File('$dataDir/key.pem').writeAsStringSync(key.privateKeyPem);
    File('$dataDir/cert.pem').writeAsStringSync(data['certificate'] as String);
    File('$dataDir/ca.pem').writeAsStringSync(data['ca_certificate'] as String);
    for (final entry in {
      'server': data['server'],
      'event': data['event'],
      'organization': data['organization'],
      'token': data['token'],
      'platform_public_key': data['platform_public_key'],
      'cloud_url': cloudUri.toString(),
      'public_key': key.publicKeyPem,
      'last_cloud_contact': DateTime.now().toUtc().toIso8601String(),
      'server_seq': '0',
      'last_hash': Protocol.genesis,
    }.entries) {
      store.setMeta(entry.key, entry.value as String);
    }
    store.audit('server.enrolled', detail: {'server': data['server'], 'hostnames': hostnames});
  } finally {
    store.close();
  }
}

/// A running local server: API + sync worker over one SQLite database.
class LocalServerApp {
  LocalServerApp._(this.store, this.authorizer, this.cloud, this.sync, this.api);

  final Store store;
  final Authorizer authorizer;
  final CloudClient cloud;
  final SyncWorker sync;
  final LocalApi api;

  static LocalServerApp open(String dataDir, {Duration syncInterval = const Duration(seconds: 5), void Function(String)? log}) {
    final store = Store.open('$dataDir/server.db');
    if (store.meta('server') == null) throw StateError('Niet geregistreerd: voer eerst `enroll` uit.');
    final key = Es256.fromPem(File('$dataDir/key.pem').readAsStringSync());
    final authorizer = Authorizer(store, key);
    final config = store.db.select('SELECT version, data FROM config WHERE id = 1');
    if (config.isNotEmpty) authorizer.config = LocalConfig.parse(config.first['version'] as String, config.first['data'] as String);

    final cloud = CloudClient(Uri.parse(store.meta('cloud_url')!).resolve('edge/'),
        token: store.meta('token'), onContact: () => store.setMeta('last_cloud_contact', DateTime.now().toUtc().toIso8601String()));
    final sync = SyncWorker(store, cloud, authorizer, PlatformVerifier(store.meta('platform_public_key')!), interval: syncInterval, log: log);
    final api = LocalApi(store, authorizer, cloud,
        certificatePem: File('$dataDir/cert.pem').readAsStringSync(),
        privateKeyPem: File('$dataDir/key.pem').readAsStringSync(),
        caPem: File('$dataDir/ca.pem').readAsStringSync(),
        log: log);
    return LocalServerApp._(store, authorizer, cloud, sync, api);
  }

  Future<void> start(InternetAddress address, int port) async {
    await api.start(address, port);
    sync.start();
  }

  Future<void> stop() async {
    sync.stop();
    await api.stop();
    store.close();
  }

  Map<String, Object?> status() => {...authorizer.summary(), 'mode': api.mode(), 'server': store.meta('server'), 'event': store.meta('event')};

  static String pretty(Object? value) => const JsonEncoder.withIndent('  ').convert(value);
}
