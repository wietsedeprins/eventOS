import 'dart:async';
import 'dart:convert';
import 'dart:io';

import 'package:sqlite3/sqlite3.dart';

import 'encoding.dart';
import 'es256.dart';
import 'protocol.dart';
import 'uuid.dart';

enum PaymentStatus {
  /// Signed authorization received and verified: the customer has paid.
  approved,

  /// The local server refused: NOT paid (no fallback exists).
  declined,

  /// No answer (connection lost, timeout): NOT paid for now. The request stays in the outbox
  /// until the operator retries it (same tx) or abandons it; no new payment starts meanwhile.
  unknown,
}

class PaymentOutcome {
  PaymentOutcome(this.status, this.tx, {this.code, this.message, this.authorization, this.replay = false});

  final PaymentStatus status;
  final String tx;
  final String? code;
  final String? message;
  final Authorization? authorization;
  final bool replay;

  bool get paid => status == PaymentStatus.approved;

  @override
  String toString() => 'PaymentOutcome(${status.name}, $tx${code != null ? ', $code' : ''})';
}

/// Reference POS client of the offline protocol (used by the simulations; the Flutter POS app
/// embeds the same logic). State lives in SQLite so a restart loses nothing:
///  - the device key, certificate, CA and the local server's public key;
///  - the device chain (seq, prev) — advanced only by an approved payment;
///  - the outbox: every request is stored BEFORE it is sent.
class PosClient {
  PosClient._(this._db, this.serverUri);

  final Database _db;
  final Uri serverUri;
  Duration timeout = const Duration(seconds: 4);

  static void _schema(Database db) {
    db.execute('PRAGMA journal_mode=WAL');
    db.execute('PRAGMA synchronous=FULL');
    db.execute('CREATE TABLE IF NOT EXISTS state (key TEXT PRIMARY KEY, value TEXT NOT NULL)');
    db.execute('''CREATE TABLE IF NOT EXISTS outbox (
      tx TEXT PRIMARY KEY, payload TEXT NOT NULL, signature TEXT NOT NULL, status TEXT NOT NULL,
      code TEXT, auth_payload TEXT, auth_signature TEXT, created_at TEXT NOT NULL, updated_at TEXT NOT NULL)''');
  }

  /// First start: key pair + CSR, enrolled through the local server with the organizer's code.
  /// [caPem] comes with the code (pairing QR) and is the only certificate the POS trusts.
  static Future<PosClient> enroll({required String dbPath, required Uri server, required String code, required String caPem, String name = 'POS'}) async {
    final key = Es256.generate();
    final client = HttpClient(context: SecurityContext(withTrustedRoots: false)..setTrustedCertificatesBytes(utf8.encode(caPem)))
      ..connectionTimeout = const Duration(seconds: 5);
    try {
      final req = await client.postUrl(server.resolve('/v1/enroll'));
      req.headers.contentType = ContentType.json;
      req.write(jsonEncode({'code': code, 'csr': key.csr('eventos-pos'), 'name': name}));
      final res = await req.close().timeout(const Duration(seconds: 15));
      final body = jsonDecode(await res.transform(utf8.decoder).join()) as Map<String, dynamic>;
      if (res.statusCode != 201) throw StateError('Enrollment failed: ${body['code'] ?? res.statusCode}');
      final data = body['data'] as Map<String, dynamic>;
      final db = sqlite3.open(dbPath);
      _schema(db);
      final values = {
        'device': data['device'],
        'terminal': data['terminal'],
        'event': data['event'],
        'currency': data['currency'],
        'key': key.privateKeyPem,
        'certificate': data['certificate'],
        'ca': caPem,
        'server_public_key': data['server_public_key'],
        'server': data['server'],
        'seq': '0',
        'prev': Protocol.genesis,
        'server_uri': server.toString(),
      };
      for (final e in values.entries) {
        db.execute('INSERT OR REPLACE INTO state (key, value) VALUES (?, ?)', [e.key, e.value as String]);
      }
      return PosClient._(db, server);
    } finally {
      client.close(force: true);
    }
  }

  /// Restart: everything comes back from the database.
  static PosClient open(String dbPath) {
    final db = sqlite3.open(dbPath);
    _schema(db);
    final uri = db.select("SELECT value FROM state WHERE key = 'server_uri'").first['value'] as String;
    return PosClient._(db, Uri.parse(uri));
  }

  String _state(String key) => _db.select('SELECT value FROM state WHERE key = ?', [key]).first['value'] as String;
  void _set(String key, String value) => _db.execute('INSERT OR REPLACE INTO state (key, value) VALUES (?, ?)', [key, value]);

  String get deviceUuid => _state('device');
  String get terminalUuid => _state('terminal');
  int get seq => int.parse(_state('seq'));
  int get pendingCount => _db.select("SELECT COUNT(*) AS n FROM outbox WHERE status = 'pending'").first['n'] as int;

  late final Es256 _key = Es256.fromPem(_state('key'));

  HttpClient _http() {
    final ctx = SecurityContext(withTrustedRoots: false)
      ..setTrustedCertificatesBytes(utf8.encode(_state('ca')))
      ..useCertificateChainBytes(utf8.encode(_state('certificate')))
      ..usePrivateKeyBytes(utf8.encode(_state('key')));
    return HttpClient(context: ctx)..connectionTimeout = const Duration(seconds: 3);
  }

  Future<(int, Map<String, dynamic>)> _call(String method, String path, [Object? body]) async {
    final client = _http();
    try {
      final req = await client.openUrl(method, serverUri.resolve(path)).timeout(timeout);
      if (body != null) {
        req.headers.contentType = ContentType.json;
        req.write(jsonEncode(body));
      }
      final res = await req.close().timeout(timeout);
      final text = await res.transform(utf8.decoder).join().timeout(timeout);
      return (res.statusCode, text.isEmpty ? <String, dynamic>{} : jsonDecode(text) as Map<String, dynamic>);
    } finally {
      client.close(force: true);
    }
  }

  /// The terminal's catalog from the local server's signed config.
  Future<Map<String, dynamic>> catalog() async {
    final (status, body) = await _call('GET', '/v1/catalog');
    if (status != 200) throw StateError('catalog: ${body['code'] ?? status}');
    return body['data'] as Map<String, dynamic>;
  }

  /// A wallet payment. Never reports success without a verified, signed authorization.
  ///
  /// While an earlier request has no definitive answer, no new payment starts: the operator
  /// first either retries it ([retryPending], the same customer is still there) or abandons it
  /// ([abandonPending], which only asks the server what happened and never authorizes anew).
  Future<PaymentOutcome> pay({required String qr, required List<PaymentLine> lines, required int amount, DateTime? at}) async {
    final pending = _db.select("SELECT tx FROM outbox WHERE status = 'pending' ORDER BY created_at LIMIT 1");
    if (pending.isNotEmpty) {
      return PaymentOutcome(PaymentStatus.unknown, pending.first['tx'] as String,
          code: 'unresolved_payment', message: 'Een vorige betaling heeft nog geen antwoord: eerst opnieuw proberen of afbreken.');
    }
    final tx = uuidV7();
    final request = PaymentRequest(
      tx: tx,
      event: _state('event'),
      device: deviceUuid,
      terminal: terminalUuid,
      seq: seq + 1,
      prev: _state('prev'),
      at: protocolTime(at ?? DateTime.now()),
      qr: qr,
      lines: lines,
      amount: amount,
      currency: _state('currency'),
    );
    _store(request);
    return _send(tx);
  }

  void _store(PaymentRequest request) {
    final payload = request.encode();
    final now = protocolTime(DateTime.now());
    _db.execute(
      'INSERT INTO outbox (tx, payload, signature, status, created_at, updated_at) VALUES (?, ?, ?, ?, ?, ?) '
      'ON CONFLICT(tx) DO UPDATE SET payload = excluded.payload, signature = excluded.signature, updated_at = excluded.updated_at',
      [request.tx, payload, _key.sign(payload), 'pending', now, now],
    );
  }

  /// Resends every request without a definitive answer (same tx and signature: the server
  /// is idempotent, so a request that already got through is never charged twice).
  Future<List<PaymentOutcome>> retryPending() async {
    final out = <PaymentOutcome>[];
    for (final row in _db.select("SELECT tx FROM outbox WHERE status = 'pending' ORDER BY created_at")) {
      out.add(await _send(row['tx'] as String));
    }
    return out;
  }

  /// The customer left: only ASK the server whether the request got through. Found → it was
  /// authorized (paid); not found → abandoned (not paid). Nothing is authorized here.
  Future<List<PaymentOutcome>> abandonPending() async {
    final out = <PaymentOutcome>[];
    for (final row in _db.select("SELECT tx, payload FROM outbox WHERE status = 'pending' ORDER BY created_at")) {
      final tx = row['tx'] as String;
      try {
        final (status, body) = await _call('GET', '/v1/payments/$tx');
        if (status == 200) {
          out.add(_approved(tx, row['payload'] as String, Signed.fromJson((body['data'] as Map)['authorization']), replay: true));
        } else if (status == 404) {
          _finish(tx, 'abandoned', code: 'abandoned');
          out.add(PaymentOutcome(PaymentStatus.declined, tx, code: 'abandoned', message: 'Betaling afgebroken: NIET betaald.'));
        } else {
          out.add(PaymentOutcome(PaymentStatus.unknown, tx, code: body['code'] as String? ?? 'http_$status'));
        }
      } on Exception catch (e) {
        out.add(PaymentOutcome(PaymentStatus.unknown, tx, code: 'no_connection', message: e.toString()));
      }
    }
    return out;
  }

  PaymentOutcome _approved(String tx, String payload, Signed? signed, {bool replay = false}) {
    final auth = signed == null ? null : Authorization.parse(signed.payload);
    // Only an authorization signed by OUR local server, for THIS exact request, counts.
    if (signed == null ||
        auth == null ||
        !Es256.verify(_state('server_public_key'), signed.payload, signed.signature) ||
        auth.tx != tx ||
        auth.request != sha256Hex(payload) ||
        auth.server != _state('server')) {
      _finish(tx, 'declined', code: 'invalid_authorization');
      return PaymentOutcome(PaymentStatus.declined, tx, code: 'invalid_authorization', message: 'Ongeldige autorisatie ontvangen: NIET betaald.');
    }
    final request = PaymentRequest.parse(payload)!;
    if (request.seq > seq) {
      _set('seq', '${request.seq}');
      _set('prev', sha256Hex(payload));
    }
    _finish(tx, 'approved', authPayload: signed.payload, authSignature: signed.signature);
    return PaymentOutcome(PaymentStatus.approved, tx, authorization: auth, replay: replay);
  }

  Future<PaymentOutcome> _send(String tx, {bool resynced = false}) async {
    final row = _db.select('SELECT payload, signature FROM outbox WHERE tx = ?', [tx]).first;
    final payload = row['payload'] as String;
    final int status;
    final Map<String, dynamic> body;
    try {
      (status, body) = await _call('POST', '/v1/payments', {'payload': payload, 'signature': row['signature']});
    } on Exception catch (e) {
      return PaymentOutcome(PaymentStatus.unknown, tx, code: 'no_connection', message: e.toString());
    }

    if (status == 200) {
      final data = body['data'] as Map<String, dynamic>;
      return _approved(tx, payload, Signed.fromJson(data['authorization']), replay: data['replay'] == true);
    }

    final code = body['code'] as String? ?? 'http_$status';
    if (code == DeclineCode.sequenceMismatch && !resynced && body['expected'] is Map) {
      // The server's view of our chain wins (e.g. after a state restore); re-sign the SAME tx.
      final expected = body['expected'] as Map;
      _set('seq', '${(expected['seq'] as int) - 1}');
      _set('prev', expected['prev'] as String);
      final old = PaymentRequest.parse(payload)!;
      _store(PaymentRequest(
        tx: tx,
        event: old.event,
        device: old.device,
        terminal: old.terminal,
        seq: expected['seq'] as int,
        prev: expected['prev'] as String,
        at: old.at,
        qr: old.qr,
        lines: old.lines,
        amount: old.amount,
        currency: old.currency,
      ));
      return _send(tx, resynced: true);
    }
    if (status >= 500 && body['code'] == null) {
      return PaymentOutcome(PaymentStatus.unknown, tx, code: code, message: 'Local Server fout');
    }
    _finish(tx, 'declined', code: code);
    return PaymentOutcome(PaymentStatus.declined, tx, code: code, message: body['message'] as String?);
  }

  void _finish(String tx, String status, {String? code, String? authPayload, String? authSignature}) {
    _db.execute('UPDATE outbox SET status = ?, code = ?, auth_payload = ?, auth_signature = ?, updated_at = ? WHERE tx = ?',
        [status, code, authPayload, authSignature, protocolTime(DateTime.now()), tx]);
  }

  /// Approved payments as stored on the device (receipts).
  List<Map<String, Object?>> approved() => _db
      .select("SELECT tx, auth_payload FROM outbox WHERE status = 'approved' ORDER BY created_at")
      .map((r) => {'tx': r['tx'], 'authorization': r['auth_payload']})
      .toList();

  void close() => _db.dispose();
}
