import 'package:eventos_visitor/core/storage/local_database.dart';
import 'package:sqflite_common_ffi/sqflite_ffi.dart';

/// Fresh in-memory SQLite database per test (sqflite_common_ffi, no device needed).
Future<LocalDatabase> openTestDatabase() {
  sqfliteFfiInit();
  return LocalDatabase.open(
    factory: databaseFactoryFfi,
    path: inMemoryDatabasePath,
  );
}
