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

/// A payment as recorded on the device: the outbox row with its request.
class PosTransaction {
  PosTransaction({required this.tx, required this.status, required this.request, required this.createdAt, this.code, this.sync});

  final String tx;

  /// pending (no definitive answer yet) · approved · declined · abandoned
  final String status;
  final String? code;
  final PaymentRequest request;
  final DateTime createdAt;

  /// The local server's sync status of an approved payment: pending (not yet in the cloud) or
  /// synced; null while unknown.
  final String? sync;

  int get amount => request.amount;
  bool get approved => status == 'approved';
}

/// The signed-in staff member of the device.
class StaffSession {
  StaffSession(this.staff, this.name, this.expiresAt);

  final String staff;
  final String name;
  final DateTime expiresAt;
}

class StaffSignInResult {
  StaffSignInResult({this.session, this.code, this.message, this.attemptsLeft});

  final StaffSession? session;
  final String? code;
  final String? message;
  final int? attemptsLeft;

  bool get ok => session != null;
}

/// Reference POS client of the offline protocol, used by the Flutter POS app and the
/// simulations. State lives in SQLite so a restart (or an app crash) loses nothing:
///  - the device certificate, CA and the local server's public key (the private key can be kept
///    outside the database, e.g. in the platform keystore: [enroll] with keyInDatabase: false);
///  - the device chain (seq, prev) — advanced only by an approved payment;
///  - the outbox: every request is stored BEFORE it is sent;
///  - the signed-in staff member (the local server verifies the kassa-PIN and keeps the session).
class PosClient {
  PosClient._(this._db, this.serverUri, [this._keyPem]);

  final Database _db;
  final Uri serverUri;
  final String? _keyPem;
  Duration timeout = const Duration(seconds: 4);

  static void _schema(Database db) {
    db.execute('PRAGMA journal_mode=WAL');
    db.execute('PRAGMA synchronous=FULL');
    db.execute('CREATE TABLE IF NOT EXISTS state (key TEXT PRIMARY KEY, value TEXT NOT NULL)');
    db.execute('''CREATE TABLE IF NOT EXISTS outbox (
      tx TEXT PRIMARY KEY, payload TEXT NOT NULL, signature TEXT NOT NULL, status TEXT NOT NULL,
      code TEXT, auth_payload TEXT, auth_signature TEXT, created_at TEXT NOT NULL, updated_at TEXT NOT NULL)''');
    final columns = db.select('PRAGMA table_info(outbox)').map((r) => r['name']).toSet();
    if (!columns.contains('sync')) db.execute('ALTER TABLE outbox ADD COLUMN sync TEXT');
  }

  /// First start: key pair + CSR, enrolled through the local server with the organizer's code.
  /// [caPem] comes with the code (pairing QR) and is the only certificate the POS trusts.
  static Future<PosClient> enroll(
      {required String dbPath, required Uri server, required String code, required String caPem, String name = 'POS', bool keyInDatabase = true}) async {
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
        if (keyInDatabase) 'key': key.privateKeyPem,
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
      return PosClient._(db, server, keyInDatabase ? null : key.privateKeyPem);
    } finally {
      client.close(force: true);
    }
  }

  /// Restart: everything comes back from the database ([privateKeyPem] when the key is kept
  /// outside it).
  static PosClient open(String dbPath, {String? privateKeyPem}) {
    final db = sqlite3.open(dbPath);
    _schema(db);
    final uri = db.select("SELECT value FROM state WHERE key = 'server_uri'").first['value'] as String;
    return PosClient._(db, Uri.parse(uri), privateKeyPem);
  }

  /// Whether [dbPath] holds an enrolled device.
  static bool isEnrolled(String dbPath) {
    if (!File(dbPath).existsSync()) return false;
    final db = sqlite3.open(dbPath);
    try {
      _schema(db);
      return db.select("SELECT 1 FROM state WHERE key = 'device'").isNotEmpty;
    } finally {
      db.dispose();
    }
  }

  String _state(String key) => _db.select('SELECT value FROM state WHERE key = ?', [key]).first['value'] as String;
  String? _stateOrNull(String key) {
    final rows = _db.select('SELECT value FROM state WHERE key = ?', [key]);
    return rows.isEmpty ? null : rows.first['value'] as String;
  }

  void _set(String key, String value) => _db.execute('INSERT OR REPLACE INTO state (key, value) VALUES (?, ?)', [key, value]);
  void _unset(String key) => _db.execute('DELETE FROM state WHERE key = ?', [key]);

  /// The device's private key (PEM). Store it in the platform keystore after enrollment.
  String get privateKeyPem => _keyPem ?? _state('key');

  String get deviceUuid => _state('device');
  String get terminalUuid => _state('terminal');
  int get seq => int.parse(_state('seq'));
  int get pendingCount => _db.select("SELECT COUNT(*) AS n FROM outbox WHERE status = 'pending'").first['n'] as int;

  late final Es256 _key = Es256.fromPem(privateKeyPem);
  String get eventUuid => _state('event');
  String get currency => _state('currency');

  HttpClient _http() {
    final ctx = SecurityContext(withTrustedRoots: false)
      ..setTrustedCertificatesBytes(utf8.encode(_state('ca')))
      ..useCertificateChainBytes(utf8.encode(_state('certificate')))
      ..usePrivateKeyBytes(utf8.encode(privateKeyPem));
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

  // --- Staff --------------------------------------------------------------------------------

  /// Staff who may work this terminal (names only).
  Future<List<Map<String, String>>> staffList() async {
    final (status, body) = await _call('GET', '/v1/staff');
    if (status != 200) throw StateError('staff: ${body['code'] ?? status}');
    return [
      for (final s in (body['data'] as List).cast<Map>()) {'user': s['user'] as String, 'name': s['name'] as String},
    ];
  }

  /// The local server verifies the kassa-PIN (also offline) and opens the session of this device.
  /// The PIN is sent over mTLS and never stored on the device.
  Future<StaffSignInResult> signIn(String staff, String pin) async {
    final (status, body) = await _call('POST', '/v1/staff/login', {'staff': staff, 'pin': pin});
    if (status == 200) {
      final data = body['data'] as Map<String, dynamic>;
      _set('staff', data['staff'] as String);
      _set('staff_name', data['name'] as String);
      _set('staff_expires_at', data['expires_at'] as String);
      return StaffSignInResult(session: this.staff);
    }
    return StaffSignInResult(code: body['code'] as String? ?? 'http_$status', message: body['message'] as String?, attemptsLeft: body['attempts_left'] as int?);
  }

  /// Ends the session here and (best effort) on the local server.
  Future<void> signOut() async {
    _unset('staff');
    _unset('staff_name');
    _unset('staff_expires_at');
    try {
      await _call('POST', '/v1/staff/logout');
    } on Exception {
      // Offline LAN: the local session is gone; the server's expires on its own.
    }
  }

  /// The staff member signed in on this device (as last confirmed by the local server).
  StaffSession? get staff {
    final uuid = _stateOrNull('staff');
    final expires = parseProtocolTime(_stateOrNull('staff_expires_at'));
    if (uuid == null || expires == null || expires.isBefore(DateTime.now())) return null;
    return StaffSession(uuid, _stateOrNull('staff_name') ?? '', expires);
  }

  // --- Status and history ---------------------------------------------------------------------

  /// The local server's view: mode (online / offline / locked), this device's payments not yet
  /// in the cloud, the staff session. Throws when the local server cannot be reached.
  Future<Map<String, dynamic>> deviceState() async {
    final (status, body) = await _call('GET', '/v1/device/state');
    if (status != 200) throw StateError('state: ${body['code'] ?? status}');
    return body['data'] as Map<String, dynamic>;
  }

  /// Updates the sync status of recent approved payments from the local server.
  Future<void> refreshSync({int limit = 200}) async {
    final (status, body) = await _call('GET', '/v1/device/transactions?limit=$limit');
    if (status != 200) throw StateError('transactions: ${body['code'] ?? status}');
    for (final row in (body['data'] as List).cast<Map>()) {
      _db.execute("UPDATE outbox SET sync = ? WHERE tx = ? AND status = 'approved'", [row['sync'], row['tx']]);
    }
  }

  /// Payments recorded on this device, newest first.
  List<PosTransaction> history({int limit = 200}) => [
        for (final r in _db.select('SELECT tx, payload, status, code, sync, created_at FROM outbox ORDER BY created_at DESC LIMIT ?', [limit]))
          PosTransaction(
            tx: r['tx'] as String,
            status: r['status'] as String,
            code: r['code'] as String?,
            sync: r['sync'] as String?,
            request: PaymentRequest.parse(r['payload'] as String)!,
            createdAt: parseProtocolTime(r['created_at'])!,
          ),
      ];

  /// The payment without a definitive answer, if any (e.g. after an app crash).
  PosTransaction? get pendingPayment => history(limit: 500).where((t) => t.status == 'pending').lastOrNull;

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
    final staff = this.staff;
    if (staff == null) {
      return PaymentOutcome(PaymentStatus.declined, '', code: DeclineCode.staffNotSignedIn, message: 'Meld je eerst aan met je kassa-PIN.');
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
      staff: staff.staff,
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
        staff: old.staff,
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
