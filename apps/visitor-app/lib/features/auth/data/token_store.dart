import 'dart:convert';

import '../../../core/storage/secure_store.dart';
import '../domain/auth_tokens.dart';
import '../domain/visitor.dart';

/// Persists the session in secure storage (Keychain / Keystore).
class TokenStore {
  TokenStore(this._store);

  static const _tokensKey = 'auth.tokens';
  static const _visitorKey = 'auth.visitor';

  final SecureStore _store;
  AuthTokens? _cached;

  Future<AuthTokens?> read() async {
    if (_cached != null) return _cached;
    final raw = await _store.read(_tokensKey);
    if (raw == null) return null;
    try {
      return _cached = AuthTokens.fromJson(
        jsonDecode(raw) as Map<String, dynamic>,
      );
    } on Object {
      await _store.delete(_tokensKey);
      return null;
    }
  }

  Future<void> save(AuthTokens tokens) async {
    _cached = tokens;
    await _store.write(_tokensKey, jsonEncode(tokens.toJson()));
  }

  Future<Visitor?> readVisitor() async {
    final raw = await _store.read(_visitorKey);
    return raw == null
        ? null
        : Visitor.fromJson(jsonDecode(raw) as Map<String, dynamic>);
  }

  Future<void> saveVisitor(Visitor visitor) =>
      _store.write(_visitorKey, jsonEncode(visitor.toJson()));

  Future<void> clear() async {
    _cached = null;
    await _store.delete(_tokensKey);
    await _store.delete(_visitorKey);
  }
}
