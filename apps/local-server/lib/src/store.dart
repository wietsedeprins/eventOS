import 'dart:convert';

import 'package:sqlite3/sqlite3.dart';

/// The local server's SQLite database (WAL, synchronous=FULL: an authorization that was
/// answered is on disk, also after a power cut).
///
///  meta          enrollment data, chain head (server_seq, last_hash), last cloud contact
///  config        last verified signed config (Ed25519)
///  devices       enrolled POS devices + their chain head (seq, prev) as seen here
///  allocations   offline budgets granted by the cloud (signed grants), spent down here
///  media         QR medium secrets of allocated wallets
///  transactions  local ledger: every authorization, hash-chained and server-signed; outbox
///  batches       sync batches in flight (resent with the same uuid after an interruption)
///  staff_sessions  the staff member signed in on each device (kassa-PIN verified here)
///  pin_attempts  failed PIN attempts per device and staff member (lockout)
///  audit_log     every decision, approved or declined
class Store {
  Store(this.db) {
    db.execute('PRAGMA journal_mode=WAL');
    db.execute('PRAGMA synchronous=FULL');
    db.execute('PRAGMA foreign_keys=ON');
    db.execute('PRAGMA busy_timeout=5000');
    _migrate();
  }

  factory Store.open(String path) => Store(sqlite3.open(path));

  factory Store.memory() => Store(sqlite3.openInMemory());

  final Database db;

  void _migrate() {
    db.execute('''
      CREATE TABLE IF NOT EXISTS meta (key TEXT PRIMARY KEY, value TEXT NOT NULL);
      CREATE TABLE IF NOT EXISTS config (id INTEGER PRIMARY KEY CHECK (id = 1), version TEXT NOT NULL, data TEXT NOT NULL, signature TEXT NOT NULL, received_at TEXT NOT NULL);
      CREATE TABLE IF NOT EXISTS devices (
        uuid TEXT PRIMARY KEY, terminal TEXT NOT NULL, name TEXT NOT NULL, status TEXT NOT NULL,
        fingerprint TEXT NOT NULL UNIQUE, public_key TEXT NOT NULL, revoked_at TEXT,
        last_seq INTEGER NOT NULL DEFAULT 0, last_hash TEXT NOT NULL DEFAULT '0000000000000000000000000000000000000000000000000000000000000000',
        last_seen_at TEXT);
      CREATE TABLE IF NOT EXISTS allocations (
        uuid TEXT PRIMARY KEY, wallet TEXT NOT NULL, amount INTEGER NOT NULL CHECK (amount > 0),
        consumed INTEGER NOT NULL DEFAULT 0, tx_count INTEGER NOT NULL DEFAULT 0,
        expires_at TEXT NOT NULL, status TEXT NOT NULL DEFAULT 'active', -- active | frozen | settled | closed
        grant_data TEXT NOT NULL, grant_signature TEXT NOT NULL, received_at TEXT NOT NULL,
        CHECK (consumed >= 0 AND consumed <= amount));
      CREATE INDEX IF NOT EXISTS allocations_wallet ON allocations (wallet, status);
      CREATE TABLE IF NOT EXISTS media (uuid TEXT PRIMARY KEY, wallet TEXT NOT NULL, secret TEXT NOT NULL);
      CREATE TABLE IF NOT EXISTS transactions (
        tx TEXT PRIMARY KEY, device TEXT NOT NULL, terminal TEXT NOT NULL, wallet TEXT NOT NULL, allocation TEXT NOT NULL REFERENCES allocations (uuid),
        amount INTEGER NOT NULL, device_payload TEXT NOT NULL, device_signature TEXT NOT NULL,
        server_payload TEXT NOT NULL, server_signature TEXT NOT NULL, server_seq INTEGER NOT NULL UNIQUE, record_hash TEXT NOT NULL,
        authorized_at TEXT NOT NULL, sync_status TEXT NOT NULL DEFAULT 'pending', -- pending | synced | rejected
        sync_result TEXT, batch TEXT, synced_at TEXT);
      CREATE INDEX IF NOT EXISTS transactions_sync ON transactions (sync_status, server_seq);
      CREATE INDEX IF NOT EXISTS transactions_wallet ON transactions (wallet, sync_status);
      CREATE INDEX IF NOT EXISTS transactions_terminal ON transactions (terminal, sync_status);
      CREATE TABLE IF NOT EXISTS batches (uuid TEXT PRIMARY KEY, created_at TEXT NOT NULL, status TEXT NOT NULL); -- open | done
      CREATE TABLE IF NOT EXISTS staff_sessions (device TEXT PRIMARY KEY, staff TEXT NOT NULL, name TEXT NOT NULL, signed_in_at TEXT NOT NULL, expires_at TEXT NOT NULL);
      CREATE TABLE IF NOT EXISTS pin_attempts (device TEXT NOT NULL, staff TEXT NOT NULL, failures INTEGER NOT NULL DEFAULT 0, locked_until TEXT, PRIMARY KEY (device, staff));
      CREATE TABLE IF NOT EXISTS audit_log (id INTEGER PRIMARY KEY AUTOINCREMENT, at TEXT NOT NULL, action TEXT NOT NULL, device TEXT, tx TEXT, detail TEXT);
    ''');
  }

  String? meta(String key) {
    final rows = db.select('SELECT value FROM meta WHERE key = ?', [key]);
    return rows.isEmpty ? null : rows.first['value'] as String;
  }

  void setMeta(String key, String value) =>
      db.execute('INSERT INTO meta (key, value) VALUES (?, ?) ON CONFLICT(key) DO UPDATE SET value = excluded.value', [key, value]);

  int metaInt(String key, [int fallback = 0]) => int.tryParse(meta(key) ?? '') ?? fallback;

  void audit(String action, {String? device, String? tx, Map<String, Object?>? detail}) {
    db.execute('INSERT INTO audit_log (at, action, device, tx, detail) VALUES (?, ?, ?, ?, ?)',
        [DateTime.now().toUtc().toIso8601String(), action, device, tx, detail == null ? null : jsonEncode(detail)]);
  }

  /// SQLite write transaction taken immediately (no other writer can interleave).
  T immediate<T>(T Function() body) {
    db.execute('BEGIN IMMEDIATE');
    try {
      final result = body();
      db.execute('COMMIT');
      return result;
    } catch (_) {
      db.execute('ROLLBACK');
      rethrow;
    }
  }

  void close() => db.dispose();
}
