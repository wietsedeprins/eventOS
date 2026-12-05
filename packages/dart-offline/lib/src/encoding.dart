import 'dart:convert';
import 'dart:typed_data';

import 'package:crypto/crypto.dart' as c;

/// base64url without padding (RFC 4648 §5), as used for every signature and QR mac.
String base64UrlNoPad(List<int> bytes) => base64Url.encode(bytes).replaceAll('=', '');

Uint8List base64UrlDecodeNoPad(String value) {
  final padded = value.padRight(value.length + (4 - value.length % 4) % 4, '=');
  return base64Url.decode(padded);
}

/// Lower-case hex SHA-256 of a UTF-8 string (chain links, request hashes).
String sha256Hex(String text) => c.sha256.convert(utf8.encode(text)).toString();

String sha256HexBytes(List<int> bytes) => c.sha256.convert(bytes).toString();

/// Protocol timestamps: UTC with milliseconds, e.g. 2026-12-05T10:00:00.123Z.
String protocolTime(DateTime time) {
  final t = time.toUtc();
  String two(int v) => v.toString().padLeft(2, '0');
  return '${t.year.toString().padLeft(4, '0')}-${two(t.month)}-${two(t.day)}T${two(t.hour)}:${two(t.minute)}:${two(t.second)}.${t.millisecond.toString().padLeft(3, '0')}Z';
}

DateTime? parseProtocolTime(Object? value) {
  if (value is! String || !RegExp(r'^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}\.\d{3}Z$').hasMatch(value)) {
    return null;
  }
  return DateTime.tryParse(value)?.toUtc();
}
