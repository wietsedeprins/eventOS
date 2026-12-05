import 'dart:convert';

import 'package:cryptography/cryptography.dart';

import '../domain/wallet_snapshot.dart';

/// Verifies Ed25519 signatures of wallet snapshots against the server's public keys.
class SnapshotVerifier {
  SnapshotVerifier(Map<String, String> publicKeys)
    : _keys = Map.unmodifiable(publicKeys);

  final Ed25519 _algorithm = Ed25519();

  /// key_id → base64url public key.
  final Map<String, String> _keys;

  bool get hasKeys => _keys.isNotEmpty;

  bool knows(String keyId) => _keys.containsKey(keyId);

  /// Returns the snapshot if the signature is valid, otherwise null.
  Future<VerifiedSnapshot?> verify(
    SignedSnapshot snapshot, {
    String? expectedWalletId,
  }) async {
    final key = _keys[snapshot.keyId];
    if (key == null) return null;
    try {
      final ok = await _algorithm.verify(
        utf8.encode(snapshot.data),
        signature: Signature(
          decodeBase64Url(snapshot.signature),
          publicKey: SimplePublicKey(
            decodeBase64Url(key),
            type: KeyPairType.ed25519,
          ),
        ),
      );
      if (!ok) return null;
      final verified = VerifiedSnapshot.fromVerifiedData(snapshot);
      if (expectedWalletId != null && verified.walletId != expectedWalletId) {
        return null;
      }
      return verified;
    } on FormatException {
      return null;
    } on TypeError {
      return null;
    }
  }
}

List<int> decodeBase64Url(String value) =>
    base64Url.decode(base64Url.normalize(value));

String encodeBase64Url(List<int> bytes) =>
    base64Url.encode(bytes).replaceAll('=', '');
