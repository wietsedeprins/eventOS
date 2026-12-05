import 'dart:convert';

import 'package:cryptography/cryptography.dart';

/// Rotating personal QR code, format EOS1 (same algorithm as the backend's QrCode):
///
///   EOS1:{medium_id}:{step}:{mac}
///   step = floor(unix_seconds / 30)
///   mac  = base64url(HMAC-SHA256(secret, "EOS1:{medium_id}:{step}")[0..16])
///
/// The code changes every 30 seconds; a screenshot is useless after about a minute.
class QrCodeGenerator {
  const QrCodeGenerator();

  static const version = 'EOS1';
  static const stepSeconds = 30;
  static const macBytes = 16;

  static final Hmac _hmac = Hmac.sha256();

  static int stepAt(DateTime time) =>
      time.toUtc().millisecondsSinceEpoch ~/ 1000 ~/ stepSeconds;

  /// Seconds until the code shown at [time] is replaced.
  static int secondsRemaining(DateTime time) =>
      stepSeconds - (time.toUtc().millisecondsSinceEpoch ~/ 1000) % stepSeconds;

  Future<String> generate({
    required String mediumId,
    required String secret,
    required int step,
  }) async {
    final message = '$version:$mediumId:$step';
    final mac = await _hmac.calculateMac(
      utf8.encode(message),
      secretKey: SecretKey(base64Url.decode(base64Url.normalize(secret))),
    );
    final truncated = mac.bytes.sublist(0, macBytes);
    return '$message:${base64Url.encode(truncated).replaceAll('=', '')}';
  }

  Future<String> codeAt({
    required String mediumId,
    required String secret,
    required DateTime time,
  }) => generate(mediumId: mediumId, secret: secret, step: stepAt(time));
}
