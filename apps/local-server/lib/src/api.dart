import 'dart:async';
import 'dart:convert';
import 'dart:io';

import 'package:eventos_offline/eventos_offline.dart';

import 'authorizer.dart';
import 'cloud.dart';
import 'net.dart';
import 'staff.dart';
import 'store.dart';

/// The local API on the event LAN: HTTPS with mutual TLS.
///
///  - the server certificate comes from the event's site CA (cloud), with the LAN host names;
///  - POS devices present their client certificate (same CA); the app additionally requires
///    its SHA-256 fingerprint to belong to an active enrolled device (revocation works without CRLs);
///  - only private / loopback source addresses are served, everything else is dropped;
///  - only /v1/health and /v1/enroll (code-protected, forwarded to the cloud) work without a
///    client certificate.
class LocalApi {
  LocalApi(this.store, this.authorizer, this.cloud, {required this.certificatePem, required this.privateKeyPem, required this.caPem, this.log})
      : staff = StaffAuth(store, authorizer);

  final Store store;
  final Authorizer authorizer;
  final CloudClient cloud;
  final String certificatePem;
  final String privateKeyPem;
  final String caPem;
  final void Function(String)? log;
  final StaffAuth staff;

  HttpServer? _server;
  static const _maxBody = 64 * 1024;

  int get port => _server!.port;

  Future<void> start(InternetAddress address, int port) async {
    final context = SecurityContext(withTrustedRoots: false)
      ..useCertificateChainBytes(utf8.encode(certificatePem))
      ..usePrivateKeyBytes(utf8.encode(privateKeyPem))
      ..setTrustedCertificatesBytes(utf8.encode(caPem))
      ..setClientAuthoritiesBytes(utf8.encode(caPem));
    _server = await HttpServer.bindSecure(address, port, context, requestClientCertificate: true, shared: false);
    _server!.idleTimeout = const Duration(seconds: 15);
    _server!.listen((req) => unawaited(_handle(req)));
  }

  Future<void> stop() async => _server?.close(force: true);

  Future<void> _handle(HttpRequest req) async {
    final res = req.response;
    try {
      final remote = req.connectionInfo?.remoteAddress;
      if (remote == null || !isPrivateAddress(remote)) {
        store.audit('api.refused_public_address', detail: {'remote': remote?.address});
        res.statusCode = HttpStatus.forbidden;
        await res.close();
        return;
      }
      res.headers.set('Cache-Control', 'no-store');
      final path = req.uri.path;

      if (req.method == 'GET' && path == '/v1/health') {
        return await _json(res, 200, {'status': 'ok', 'mode': mode(), 'server': store.meta('server'), 'event': store.meta('event')});
      }
      if (req.method == 'POST' && path == '/v1/enroll') {
        return await _enroll(req, res);
      }

      // Everything else: an enrolled, active device (mutual TLS + fingerprint).
      final cert = req.certificate;
      final fingerprint = cert == null ? null : sha256HexBytes(cert.der);
      final rows = fingerprint == null ? const [] : store.db.select('SELECT * FROM devices WHERE fingerprint = ?', [fingerprint]);
      if (rows.isEmpty) {
        return await _json(res, 401, {'code': 'unknown_device', 'message': 'Geen geldig toestelcertificaat.'});
      }
      final device = rows.first;
      if (device['status'] != 'active') {
        store.audit('api.revoked_device', device: device['uuid'] as String);
        return await _json(res, 403, {'code': DeclineCode.deviceRevoked, 'message': 'Dit toestel is ingetrokken.'});
      }

      if (req.method == 'POST' && path == '/v1/payments') {
        final body = await _body(req);
        final signed = Signed.fromJson(body);
        if (signed == null) return await _json(res, 400, {'code': DeclineCode.invalidRequest, 'message': 'payload en signature zijn verplicht.'});
        final decision = authorizer.authorize(device['uuid'] as String, signed.payload, signed.signature);
        // Console log without amounts, wallets or QR codes: those stay in the database.
        if (decision.approved) log?.call('authorized a payment for ${device['name']}');
        return await _json(res, decision.status, decision.body);
      }
      if (req.method == 'GET' && path.startsWith('/v1/payments/')) {
        final tx = path.substring('/v1/payments/'.length);
        final row = store.db.select('SELECT server_payload, server_signature, sync_status FROM transactions WHERE tx = ? AND device = ?', [tx, device['uuid']]);
        if (row.isEmpty) return await _json(res, 404, {'code': 'not_found', 'message': 'Onbekende betaling.'});
        return await _json(res, 200, {
          'data': {
            'authorization': {'payload': row.first['server_payload'], 'signature': row.first['server_signature']},
            'sync': row.first['sync_status'],
          }
        });
      }
      if (req.method == 'GET' && path == '/v1/device/state') {
        final unsynced = store.db.select("SELECT COUNT(*) AS n FROM transactions WHERE device = ? AND sync_status = 'pending'", [device['uuid']]).first['n'];
        return await _json(res, 200, {
          'data': {
            'seq': device['last_seq'],
            'prev': device['last_hash'],
            'mode': mode(),
            'unsynced': unsynced,
            'last_cloud_contact': store.meta('last_cloud_contact'),
            'config_version': authorizer.config?.version,
            'staff': staff.session(device['uuid'] as String),
          }
        });
      }
      // This device's own authorizations and whether the cloud has them yet (sync status).
      if (req.method == 'GET' && path == '/v1/device/transactions') {
        final limit = (int.tryParse(req.uri.queryParameters['limit'] ?? '') ?? 100).clamp(1, 500);
        final rows = store.db
            .select('SELECT tx, sync_status, authorized_at FROM transactions WHERE device = ? ORDER BY server_seq DESC LIMIT ?', [device['uuid'], limit]);
        return await _json(res, 200, {
          'data': [
            for (final r in rows) {'tx': r['tx'], 'sync': r['sync_status'], 'authorized_at': r['authorized_at']}
          ]
        });
      }
      if (req.method == 'GET' && path == '/v1/staff') {
        return await _json(res, 200, {'data': staff.list(device['terminal'] as String)});
      }
      if (req.method == 'POST' && path == '/v1/staff/login') {
        final decision = await staff.signIn(Map<String, Object?>.from(device), await _body(req));
        return await _json(res, decision.status, decision.body);
      }
      if (req.method == 'POST' && path == '/v1/staff/logout') {
        staff.signOut(device['uuid'] as String);
        return await _json(res, 200, {
          'data': {'signed_out': true}
        });
      }
      if (req.method == 'GET' && path == '/v1/catalog') {
        final config = authorizer.config;
        if (config == null) return await _json(res, 503, {'code': DeclineCode.notConfigured, 'message': 'Nog geen configuratie.'});
        final terminal = device['terminal'] as String;
        final pos = config.pointOfSaleOf(terminal);
        final products = config.catalogFor(terminal).values.toList();
        final used = {for (final p in products) p['category']};
        return await _json(res, 200, {
          'data': {
            'config_version': config.version,
            'event': {'uuid': config.eventUuid, 'name': config.eventName},
            'point_of_sale': pos == null ? null : {'uuid': pos['uuid'], 'name': pos['name']},
            'terminal': {'uuid': terminal, 'name': config.terminal(terminal)?['name']},
            'device': {'uuid': device['uuid'], 'name': device['name']},
            'currency': config.currency,
            'mode': mode(),
            'categories': [
              for (final c in config.categories)
                if (used.contains(c['uuid'])) c,
            ],
            'products': products,
          },
        });
      }
      return await _json(res, 404, {'code': 'not_found', 'message': 'Onbekend pad.'});
    } on _TooLarge {
      return await _json(res, 413, {'code': 'too_large', 'message': 'Aanvraag te groot.'});
    } on FormatException {
      return await _json(res, 400, {'code': DeclineCode.invalidRequest, 'message': 'Ongeldige JSON.'});
    } catch (e, st) {
      log?.call('api error: $e\n$st');
      try {
        return await _json(res, 500, {'code': 'internal_error', 'message': 'Interne fout: NIET betaald.'});
      } catch (_) {}
    }
  }

  /// online: recent cloud contact · offline: none, still authorizing · locked: offline too long.
  String mode() {
    final contact = DateTime.tryParse(store.meta('last_cloud_contact') ?? '');
    final config = authorizer.config;
    if (contact == null || config == null) return 'locked';
    final age = DateTime.now().toUtc().difference(contact);
    if (age.inMinutes >= config.maxOfflineMinutes) return 'locked';
    return age.inSeconds <= 30 && store.meta('cloud_state') != 'down' ? 'online' : 'offline';
  }

  Future<void> _enroll(HttpRequest req, HttpResponse res) async {
    final body = await _body(req);
    if (body is! Map || body['code'] is! String || body['csr'] is! String) {
      return await _json(res, 422, {'code': 'invalid_request', 'message': 'code en csr zijn verplicht.'});
    }
    try {
      final data = (await cloud.post('devices/enroll', {'code': body['code'], 'csr': body['csr']}))['data'] as Map<String, dynamic>;
      store.immediate(() {
        store.db.execute(
          'INSERT INTO devices (uuid, terminal, name, status, fingerprint, public_key) VALUES (?, ?, ?, ?, ?, ?) '
          'ON CONFLICT(uuid) DO UPDATE SET status = excluded.status, fingerprint = excluded.fingerprint, public_key = excluded.public_key',
          [data['device'], data['terminal'], data['name'], 'active', data['certificate_fingerprint'], data['public_key']],
        );
        store.audit('device.enrolled', device: data['device'] as String);
      });
      return await _json(res, 201, {
        'data': {
          'device': data['device'],
          'terminal': data['terminal'],
          'certificate': data['certificate'],
          'ca_certificate': data['ca_certificate'],
          'server': store.meta('server'),
          'server_public_key': store.meta('public_key'),
          'event': store.meta('event'),
          'currency': authorizer.config?.currency ?? 'EUR',
        },
      });
    } on CloudError catch (e) {
      return await _json(res, e.status, {'code': e.code ?? 'enrollment_failed', 'message': e.body['detail'] ?? e.body['message'] ?? 'Registratie geweigerd.'});
    } on CloudUnavailable {
      return await _json(res, 503, {'code': 'cloud_unavailable', 'message': 'Toestellen registreren vereist een verbinding met EventOS Cloud.'});
    }
  }

  Future<Object?> _body(HttpRequest req) async {
    final bytes = <int>[];
    await for (final chunk in req) {
      bytes.addAll(chunk);
      if (bytes.length > _maxBody) throw _TooLarge();
    }
    return bytes.isEmpty ? null : jsonDecode(utf8.decode(bytes));
  }

  Future<void> _json(HttpResponse res, int status, Map<String, Object?> body) async {
    res.statusCode = status;
    res.headers.contentType = ContentType.json;
    res.write(jsonEncode(body));
    await res.close();
  }
}

class _TooLarge implements Exception {}
