import 'dart:convert';

import 'package:cryptography/cryptography.dart';

import 'encoding.dart';

/// Verifies cloud documents (config, allocation grants) signed with the platform's Ed25519 key
/// (backend SnapshotSigner). The public key is pinned at enrollment.
class PlatformVerifier {
  PlatformVerifier(String publicKeyBase64) : _key = SimplePublicKey(base64.decode(publicKeyBase64), type: KeyPairType.ed25519);

  final SimplePublicKey _key;
  static final _algorithm = Ed25519();

  Future<bool> verify(String data, String signature) async {
    try {
      final bytes = base64UrlDecodeNoPad(signature);
      if (bytes.length != 64) return false;
      return await _algorithm.verify(utf8.encode(data), signature: Signature(bytes, publicKey: _key));
    } catch (_) {
      return false;
    }
  }
}
