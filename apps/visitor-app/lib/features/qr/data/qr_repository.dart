import 'dart:convert';

import 'package:dio/dio.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';

import '../../../core/api/api_exception.dart';
import '../../../core/providers.dart';
import '../../../core/storage/secure_store.dart';
import '../../wallet/domain/wallet.dart';
import '../domain/qr_credential.dart';

/// Issues, renews and blocks the personal QR code of a wallet.
///
/// The secret is returned by the server exactly once and stored in secure storage
/// (never in SQLite, logs or analytics). Renewing replaces it; blocking deletes it.
class QrRepository {
  QrRepository({required this.dio, required this.store});

  static const keyPrefix = 'qr.';

  final Dio dio;
  final SecureStore store;

  String _key(String walletId) => '$keyPrefix$walletId';

  Future<QrCredential?> credential(String walletId) async {
    final raw = await store.read(_key(walletId));
    if (raw == null) return null;
    try {
      return QrCredential.fromJson(jsonDecode(raw) as Map<String, dynamic>);
    } on Object {
      await store.delete(_key(walletId));
      return null;
    }
  }

  /// Server-side status (active / none). Used to detect a code blocked from another device.
  Future<QrStatus?> status(String walletId) async {
    final data = await _call(
      () => dio.get<Map<String, dynamic>>('/visitor/wallets/$walletId/qr'),
    );
    final raw = data['data'];
    return raw is Map ? QrStatus.fromJson(raw.cast<String, dynamic>()) : null;
  }

  /// Issues a new code (or renews it). The previous code stops working immediately.
  Future<QrCredential> issue(String walletId) async {
    final data = await _call(
      () => dio.post<Map<String, dynamic>>('/visitor/wallets/$walletId/qr'),
    );
    final body = data['data'] as Map<String, dynamic>;
    if (body['format'] != 'EOS1' || body['step_seconds'] != 30) {
      throw const ApiException(
        message: 'Onbekend QR-formaat. Werk de app bij.',
        code: 'unsupported_qr_format',
      );
    }
    final credential = QrCredential(
      walletId: walletId,
      mediumId: body['id'] as String,
      secret: body['secret'] as String,
      issuedAt: DateTime.now().toUtc(),
    );
    await store.write(_key(walletId), jsonEncode(credential.toJson()));
    return credential;
  }

  /// Blocks the active code on the server (lost/stolen) and removes the local secret.
  Future<void> block(String walletId, {String reason = 'lost'}) async {
    try {
      await _call(
        () => dio.post<Map<String, dynamic>>(
          '/visitor/wallets/$walletId/qr/block',
          data: {'reason': reason},
        ),
      );
    } on ApiException catch (e) {
      if (e.code != 'no_active_qr') rethrow;
    }
    await store.delete(_key(walletId));
  }

  /// The server no longer knows this medium as active (blocked or renewed elsewhere).
  Future<void> forget(String walletId) => store.delete(_key(walletId));

  Future<void> clearAll() => store.deleteAll(prefix: keyPrefix);

  Future<Map<String, dynamic>> _call(
    Future<Response<dynamic>> Function() request,
  ) async {
    try {
      final data = (await request()).data;
      return data is Map<String, dynamic> ? data : const {};
    } on DioException catch (e) {
      throw ApiException.fromDio(e);
    }
  }
}

final qrRepositoryProvider = Provider<QrRepository>(
  (ref) => QrRepository(
    dio: ref.watch(dioProvider),
    store: ref.watch(secureStoreProvider),
  ),
);
