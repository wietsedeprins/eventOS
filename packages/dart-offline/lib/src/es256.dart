import 'dart:convert';
import 'dart:typed_data';

import 'package:basic_utils/basic_utils.dart';
import 'package:pointycastle/asn1.dart' as asn1;

import 'encoding.dart';

/// ECDSA P-256 / SHA-256 ("ES256") as used on the event network.
///
/// Signatures are DER (SEQUENCE { r, s }) in base64url without padding — byte-compatible with
/// PHP's openssl_sign/openssl_verify (OPENSSL_ALGO_SHA256), tested in both directions with
/// docs/test-vectors/es256.json. They always cover the exact payload bytes as sent.
class Es256 {
  Es256._(this.privateKey, this.publicKey);

  final ECPrivateKey privateKey;
  final ECPublicKey publicKey;

  static Es256 generate() {
    final pair = CryptoUtils.generateEcKeyPair(curve: 'prime256v1');
    return Es256._(pair.privateKey as ECPrivateKey, pair.publicKey as ECPublicKey);
  }

  /// From a SEC1 "EC PRIVATE KEY" PEM (what [privateKeyPem] writes).
  static Es256 fromPem(String privatePem) {
    final priv = CryptoUtils.ecPrivateKeyFromPem(privatePem);
    final params = priv.parameters!;
    final q = params.G * priv.d!;
    return Es256._(priv, ECPublicKey(q, params));
  }

  String get privateKeyPem => CryptoUtils.encodeEcPrivateKeyToPem(privateKey);

  String get publicKeyPem => CryptoUtils.encodeEcPublicKeyToPem(publicKey);

  /// PKCS#10 request; the CA decides the certificate's extensions, the CN is informational.
  String csr(String commonName) => X509Utils.generateEccCsrPem({'CN': commonName}, privateKey, publicKey);

  String sign(String message) {
    final sig = CryptoUtils.ecSign(privateKey, Uint8List.fromList(utf8.encode(message)), algorithmName: 'SHA-256/ECDSA');
    final der = asn1.ASN1Sequence(elements: [asn1.ASN1Integer(sig.r), asn1.ASN1Integer(sig.s)]).encode();
    return base64UrlNoPad(der);
  }

  /// Verifies a DER/base64url signature against a SubjectPublicKeyInfo PEM ("PUBLIC KEY").
  static bool verify(String publicKeyPem, String message, String signature) {
    try {
      final key = CryptoUtils.ecPublicKeyFromPem(publicKeyPem);
      if (key.parameters?.domainName != 'prime256v1') return false;
      final der = base64UrlDecodeNoPad(signature);
      if (der.isEmpty || der.length > 80) return false;
      final seq = asn1.ASN1Parser(der).nextObject();
      if (seq is! asn1.ASN1Sequence || seq.elements == null || seq.elements!.length != 2) return false;
      final r = seq.elements![0], s = seq.elements![1];
      if (r is! asn1.ASN1Integer || s is! asn1.ASN1Integer) return false;
      return CryptoUtils.ecVerify(key, Uint8List.fromList(utf8.encode(message)), ECSignature(r.integer!, s.integer!), algorithm: 'SHA-256/ECDSA');
    } catch (_) {
      return false;
    }
  }

  /// SHA-256 over the certificate's DER (what the local server compares on mTLS).
  static String certificateFingerprint(String certificatePem) {
    final body = certificatePem.replaceAll(RegExp(r'-----(BEGIN|END) CERTIFICATE-----'), '').replaceAll(RegExp(r'\s'), '');
    return sha256HexBytes(base64.decode(body));
  }
}
