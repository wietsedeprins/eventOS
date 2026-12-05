import 'package:path/path.dart' as p;
import 'package:sqflite/sqflite.dart';

/// Local SQLite database: offline copies of public event information, the last
/// verified wallet snapshots and transaction history. No secrets are stored here.
///
/// Wallet snapshots are stored exactly as signed by the server and verified again
/// on every read; the app has no code path that changes an amount locally.
class LocalDatabase {
  LocalDatabase._(this.db);

  static const int schemaVersion = 1;

  final Database db;

  static Future<LocalDatabase> open({
    DatabaseFactory? factory,
    String? path,
  }) async {
    final dbFactory = factory ?? databaseFactory;
    final dbPath =
        path ??
        p.join(await dbFactory.getDatabasesPath(), 'eventos_visitor.db');
    final db = await dbFactory.openDatabase(
      dbPath,
      options: OpenDatabaseOptions(
        version: schemaVersion,
        onConfigure: (db) => db.execute('PRAGMA foreign_keys = ON'),
        onCreate: (db, version) => _migrate(db, 0, version),
        onUpgrade: _migrate,
      ),
    );
    return LocalDatabase._(db);
  }

  static Future<void> _migrate(Database db, int from, int to) async {
    if (from < 1) {
      await db.execute('''
        CREATE TABLE events (
          id TEXT PRIMARY KEY,
          json TEXT NOT NULL,
          starts_at TEXT NOT NULL,
          cached_at TEXT NOT NULL
        )''');
      await db.execute('''
        CREATE TABLE wallet_snapshots (
          wallet_id TEXT PRIMARY KEY,
          data TEXT NOT NULL,
          signature TEXT NOT NULL,
          key_id TEXT NOT NULL,
          wallet_json TEXT NOT NULL,
          received_at TEXT NOT NULL
        )''');
      await db.execute('''
        CREATE TABLE wallet_transactions (
          id TEXT NOT NULL,
          wallet_id TEXT NOT NULL,
          json TEXT NOT NULL,
          occurred_at TEXT NOT NULL,
          PRIMARY KEY (wallet_id, id)
        )''');
      await db.execute('''
        CREATE TABLE meta (
          key TEXT PRIMARY KEY,
          value TEXT NOT NULL
        )''');
    }
  }

  Future<String?> getMeta(String key) async {
    final rows = await db.query(
      'meta',
      where: 'key = ?',
      whereArgs: [key],
      limit: 1,
    );
    return rows.isEmpty ? null : rows.first['value'] as String;
  }

  Future<void> setMeta(String key, String? value) async {
    if (value == null) {
      await db.delete('meta', where: 'key = ?', whereArgs: [key]);
    } else {
      await db.insert('meta', {
        'key': key,
        'value': value,
      }, conflictAlgorithm: ConflictAlgorithm.replace);
    }
  }

  /// Removes personal data (wallets, history, selection) on logout. Public event
  /// information stays cached.
  Future<void> clearPersonalData() async {
    await db.transaction((txn) async {
      await txn.delete('wallet_snapshots');
      await txn.delete('wallet_transactions');
      await txn.delete('meta');
    });
  }

  Future<void> close() => db.close();
}
