import 'dart:convert';

import 'package:crypto/crypto.dart' as c;

import 'encoding.dart';

/// Rotating visitor QR code "EOS1" — same algorithm as the backend (Wallet/Qr/QrCode.php)
/// and the visitor app; tested against docs/test-vectors/qr-eos1.json.
class QrCode {
  static const version = 'EOS1';
  static const stepSeconds = 30;
  static const window = 1;

  static int step(int unixSeconds) => unixSeconds ~/ stepSeconds;

  static String generate(String mediumUuid, String secret, int step) {
    final message = '$version:$mediumUuid:$step';
    final mac = c.Hmac(c.sha256, base64UrlDecodeNoPad(secret)).convert(utf8.encode(message)).bytes.sublist(0, 16);
    return '$message:${base64UrlNoPad(mac)}';
  }

  static final _pattern = RegExp(r'^EOS1:([0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}):(\d{1,12}):([A-Za-z0-9_-]{22})$');

  /// (medium uuid, step) or null.
  static (String, int)? parse(String code) {
    final m = _pattern.firstMatch(code);
    return m == null ? null : (m.group(1)!, int.parse(m.group(2)!));
  }

  /// Constant-time comparison, ±[window] steps around [unixSeconds].
  static bool verify(String code, String mediumUuid, String secret, int unixSeconds) {
    final parsed = parse(code);
    if (parsed == null || parsed.$1 != mediumUuid) return false;
    if ((parsed.$2 - step(unixSeconds)).abs() > window) return false;
    final expected = utf8.encode(generate(mediumUuid, secret, parsed.$2));
    final given = utf8.encode(code);
    if (expected.length != given.length) return false;
    var diff = 0;
    for (var i = 0; i < expected.length; i++) {
      diff |= expected[i] ^ given[i];
    }
    return diff == 0;
  }
}
