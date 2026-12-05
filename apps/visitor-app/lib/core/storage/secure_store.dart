import 'package:flutter_secure_storage/flutter_secure_storage.dart';

/// Storage for secrets (tokens, QR secrets): Keychain on iOS, Keystore-backed
/// encrypted storage on Android. Never SQLite or shared preferences.
abstract class SecureStore {
  Future<String?> read(String key);
  Future<void> write(String key, String value);
  Future<void> delete(String key);
  Future<void> deleteAll({String prefix = ''});
}

class FlutterSecureStore implements SecureStore {
  FlutterSecureStore([FlutterSecureStorage? storage])
    : _storage =
          storage ??
          const FlutterSecureStorage(
            iOptions: IOSOptions(
              accessibility: KeychainAccessibility.first_unlock_this_device,
            ),
          );

  final FlutterSecureStorage _storage;

  @override
  Future<String?> read(String key) => _storage.read(key: key);

  @override
  Future<void> write(String key, String value) =>
      _storage.write(key: key, value: value);

  @override
  Future<void> delete(String key) => _storage.delete(key: key);

  @override
  Future<void> deleteAll({String prefix = ''}) async {
    if (prefix.isEmpty) {
      await _storage.deleteAll();
      return;
    }
    final all = await _storage.readAll();
    for (final key in all.keys.where((k) => k.startsWith(prefix))) {
      await _storage.delete(key: key);
    }
  }
}

/// In-memory implementation for tests.
class MemorySecureStore implements SecureStore {
  final Map<String, String> values = {};

  @override
  Future<String?> read(String key) async => values[key];

  @override
  Future<void> write(String key, String value) async => values[key] = value;

  @override
  Future<void> delete(String key) async => values.remove(key);

  @override
  Future<void> deleteAll({String prefix = ''}) async =>
      values.removeWhere((key, _) => key.startsWith(prefix));
}
