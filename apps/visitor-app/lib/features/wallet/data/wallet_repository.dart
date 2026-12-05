import 'dart:convert';

import 'package:dio/dio.dart';
import 'package:sqflite/sqflite.dart';

import '../../../core/api/api_exception.dart';
import '../../../core/api/auth_interceptor.dart';
import '../../../core/storage/local_database.dart';
import '../domain/wallet.dart';
import '../domain/wallet_snapshot.dart';
import 'snapshot_verifier.dart';

/// Wallets of the visitor.
///
/// Offline rules:
/// - The last snapshot is stored exactly as signed and re-verified on every read.
///   A snapshot that fails verification (e.g. edited in the database) is deleted and
///   no balance is shown.
/// - A newer snapshot never gets replaced by an older one (version check).
/// - There is no method that changes a balance locally: top-ups are only *prepared*
///   here; the balance changes when the server says so.
class WalletRepository {
  WalletRepository({
    required this.dio,
    required this.db,
    Map<String, String> pinnedKeys = const {},
  }) : _pinnedKeys = Map.unmodifiable(pinnedKeys);

  static const _keysMeta = 'snapshot_public_keys';

  final Dio dio;
  final LocalDatabase db;
  final Map<String, String> _pinnedKeys;
  SnapshotVerifier? _verifier;

  /// Opens (or returns) the wallet for an event: POST /visitor/events/{id}/wallet.
  Future<WalletView> openForEvent(String eventId) async {
    final data = await _call(
      () => dio.post<Map<String, dynamic>>('/visitor/events/$eventId/wallet'),
    );
    return _store(WalletInfo.fromJson(data['data'] as Map<String, dynamic>));
  }

  Future<List<WalletView>> list() async {
    try {
      final data = await _call(
        () => dio.get<Map<String, dynamic>>('/visitor/wallets'),
      );
      final views = <WalletView>[];
      for (final item in data['data'] as List) {
        views.add(
          await _store(WalletInfo.fromJson(item as Map<String, dynamic>)),
        );
      }
      return views;
    } on ApiException catch (e) {
      if (!e.isNetworkError) rethrow;
      return cachedWallets();
    }
  }

  Future<WalletView> get(String walletId) async {
    try {
      final data = await _call(
        () => dio.get<Map<String, dynamic>>('/visitor/wallets/$walletId'),
      );
      return await _store(
        WalletInfo.fromJson(data['data'] as Map<String, dynamic>),
      );
    } on ApiException catch (e) {
      if (!e.isNetworkError) rethrow;
      final cached = await cachedWallet(walletId);
      if (cached == null) rethrow;
      return cached;
    }
  }

  /// The wallet for an event if the visitor already opened one (server first, then cache).
  Future<WalletView?> forEvent(String eventId) async {
    final all = await list();
    for (final view in all) {
      if (view.wallet.event.id == eventId) return view;
    }
    return null;
  }

  Future<({List<WalletTransaction> items, bool fromCache, String? nextBefore})>
  transactions(String walletId, {String? before}) async {
    try {
      final data = await _call(
        () => dio.get<Map<String, dynamic>>(
          '/visitor/wallets/$walletId/transactions',
          queryParameters: {'limit': 50, 'before': ?before},
        ),
      );
      final items = (data['data'] as List)
          .map((e) => WalletTransaction.fromJson(e as Map<String, dynamic>))
          .toList();
      final batch = db.db.batch();
      for (final (index, raw) in (data['data'] as List).indexed) {
        batch.insert('wallet_transactions', {
          'id': items[index].id,
          'wallet_id': walletId,
          'json': jsonEncode(raw),
          'occurred_at': items[index].occurredAt.toUtc().toIso8601String(),
        }, conflictAlgorithm: ConflictAlgorithm.replace);
      }
      await batch.commit(noResult: true);
      return (
        items: items,
        fromCache: false,
        nextBefore: (data['meta'] as Map?)?['next_before'] as String?,
      );
    } on ApiException catch (e) {
      if (!e.isNetworkError || before != null) rethrow;
      final rows = await db.db.query(
        'wallet_transactions',
        where: 'wallet_id = ?',
        whereArgs: [walletId],
        orderBy: 'occurred_at DESC',
      );
      return (
        items: rows
            .map(
              (r) => WalletTransaction.fromJson(
                jsonDecode(r['json'] as String) as Map<String, dynamic>,
              ),
            )
            .toList(),
        fromCache: true,
        nextBefore: null,
      );
    }
  }

  /// Starts an online top-up and returns the provider's checkout URL. The
  /// idempotency key must be generated once per user intent and reused on
  /// retries, so a retry never creates a second payment.
  Future<PreparedTopup> prepareTopup(
    String walletId, {
    required int amount,
    required String idempotencyKey,
  }) async {
    final data = await _call(
      () => dio.post<Map<String, dynamic>>(
        '/visitor/wallets/$walletId/topups',
        data: {'amount': amount},
        options: Options(headers: {'Idempotency-Key': idempotencyKey}),
      ),
    );
    return PreparedTopup.fromJson(data['data'] as Map<String, dynamic>);
  }

  /// Current status of a top-up (the server asks the provider while it is open).
  Future<PreparedTopup> topupStatus(String walletId, String topupId) async {
    final data = await _call(
      () => dio.get<Map<String, dynamic>>(
        '/visitor/wallets/$walletId/topups/$topupId',
      ),
    );
    return PreparedTopup.fromJson(data['data'] as Map<String, dynamic>);
  }

  Future<List<WalletView>> cachedWallets() async {
    final rows = await db.db.query(
      'wallet_snapshots',
      orderBy: 'received_at DESC',
    );
    final views = <WalletView>[];
    for (final row in rows) {
      final view = await _fromRow(row);
      if (view != null) views.add(view);
    }
    return views;
  }

  Future<WalletView?> cachedWallet(String walletId) async {
    final rows = await db.db.query(
      'wallet_snapshots',
      where: 'wallet_id = ?',
      whereArgs: [walletId],
      limit: 1,
    );
    return rows.isEmpty ? null : _fromRow(rows.first);
  }

  Future<WalletView> _store(WalletInfo wallet) async {
    final verified = await (await _verifierFor(wallet.snapshot.keyId))
        .verify(wallet.snapshot, expectedWalletId: wallet.id);
    if (verified == null) {
      // Never show (or store) an amount that is not signed by the server.
      return WalletView(wallet: wallet, balance: null, fromCache: false);
    }

    final existing = await cachedWallet(wallet.id);
    if (existing?.balance != null &&
        existing!.balance!.version > verified.version) {
      return existing;
    }

    final now = DateTime.now().toUtc();
    await db.db.insert('wallet_snapshots', {
      'wallet_id': wallet.id,
      'data': wallet.snapshot.data,
      'signature': wallet.snapshot.signature,
      'key_id': wallet.snapshot.keyId,
      'wallet_json': jsonEncode(wallet.json),
      'received_at': now.toIso8601String(),
    }, conflictAlgorithm: ConflictAlgorithm.replace);
    return WalletView(
      wallet: wallet,
      balance: verified,
      fromCache: false,
      receivedAt: now,
    );
  }

  Future<WalletView?> _fromRow(Map<String, Object?> row) async {
    final snapshot = SignedSnapshot(
      data: row['data'] as String,
      signature: row['signature'] as String,
      keyId: row['key_id'] as String,
    );
    final walletId = row['wallet_id'] as String;
    final verified = await (await _verifierFor(
      snapshot.keyId,
      allowNetwork: false,
    )).verify(snapshot, expectedWalletId: walletId);
    if (verified == null) {
      await db.db.delete(
        'wallet_snapshots',
        where: 'wallet_id = ?',
        whereArgs: [walletId],
      );
      return null;
    }
    final wallet = WalletInfo.fromJson(
      jsonDecode(row['wallet_json'] as String) as Map<String, dynamic>,
    );
    if (wallet.id != walletId) return null;
    return WalletView(
      wallet: wallet,
      balance: verified,
      fromCache: true,
      receivedAt: DateTime.parse(row['received_at'] as String),
    );
  }

  /// Keys: pinned at build time (--dart-define=SNAPSHOT_PUBLIC_KEYS=kid:key) plus keys
  /// fetched over HTTPS from /public/keys and remembered locally.
  Future<SnapshotVerifier> _verifierFor(
    String keyId, {
    bool allowNetwork = true,
  }) async {
    var verifier = _verifier ??= SnapshotVerifier({
      ..._pinnedKeys,
      ...await _storedKeys(),
    });
    if (!verifier.knows(keyId) && allowNetwork) {
      try {
        final response = await dio.get<Map<String, dynamic>>(
          '/public/keys',
          options: Options(extra: {AuthInterceptor.skipAuth: true}),
        );
        final fetched = <String, String>{
          for (final k in response.data!['data'] as List)
            if ((k as Map)['algorithm'] == 'Ed25519')
              k['key_id'] as String: k['public_key'] as String,
        };
        final stored = {...await _storedKeys(), ...fetched};
        await db.setMeta(_keysMeta, jsonEncode(stored));
        verifier = _verifier = SnapshotVerifier({..._pinnedKeys, ...stored});
      } on DioException {
        // Offline: verification uses the known keys only.
      }
    }
    return verifier;
  }

  Future<Map<String, String>> _storedKeys() async {
    final raw = await db.getMeta(_keysMeta);
    return raw == null
        ? <String, String>{}
        : (jsonDecode(raw) as Map<String, dynamic>).cast<String, String>();
  }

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

/// Parses `kid:base64url,kid2:base64url` from --dart-define=SNAPSHOT_PUBLIC_KEYS.
Map<String, String> parsePinnedKeys(String raw) => {
  for (final part
      in raw.split(',').map((s) => s.trim()).where((s) => s.contains(':')))
    part.substring(0, part.indexOf(':')): part.substring(part.indexOf(':') + 1),
};
