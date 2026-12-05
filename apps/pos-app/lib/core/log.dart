import 'package:flutter/foundation.dart';

/// Logging without sensitive data. The POS never logs QR codes, wallet or medium ids, amounts,
/// PINs, tokens or keys: log lines carry the event and opaque ids (tx) only, and everything that
/// reaches [debugPrint] (including Flutter's own error reports) passes through [redact] first.
class PosLog {
  PosLog._();

  static final List<String> _buffer = [];

  /// The last log lines (shown on the device info screen for support).
  static List<String> get recent => List.unmodifiable(_buffer);

  static void info(String event, [Map<String, Object?> fields = const {}]) {
    final safe = {
      for (final e in fields.entries)
        if (!_sensitiveKeys.contains(e.key)) e.key: e.value,
    };
    final line = '${DateTime.now().toIso8601String()} $event${safe.isEmpty ? '' : ' $safe'}';
    debugPrint(line);
  }

  static const _sensitiveKeys = {'qr', 'pin', 'token', 'password', 'amount', 'balance', 'wallet', 'medium', 'secret', 'key', 'lines', 'total'};

  static final List<(RegExp, String)> _patterns = [
    // Rotating wallet QR codes (EOS1:<medium>:<step>:<mac>) and anything shaped like one.
    (RegExp(r'EOS1:[^\s"]+'), 'EOS1:[qr]'),
    (RegExp(r'-----BEGIN [A-Z ]+-----[\s\S]*?-----END [A-Z ]+-----'), '[pem]'),
    (RegExp(r'Bearer\s+[A-Za-z0-9|._\-]+', caseSensitive: false), 'Bearer [token]'),
    (RegExp(r'"(pin|password|token|qr|amount|unit|deposit|balance|secret|key)"\s*:\s*("[^"]*"|-?\d+)'), r'"$1":"[redacted]"'),
    (RegExp(r'\b(pin|password|token|qr|amount|balance)=\S+', caseSensitive: false), r'$1=[redacted]'),
    // Money as people write it.
    (RegExp(r'€\s?-?\d[\d.,]*|-?\d[\d.,]*\s?(€|EUR)\b'), '[bedrag]'),
    (RegExp(r'\$2[aby]\$\d\d\$[./A-Za-z0-9]{53}'), '[hash]'),
  ];

  static String redact(String message) {
    var out = message;
    for (final (pattern, replacement) in _patterns) {
      out = out.replaceAllMapped(pattern, (m) => _expand(replacement, m));
    }
    return out;
  }

  static String _expand(String template, Match m) => template.replaceAllMapped(RegExp(r'\$(\d)'), (g) => m.group(int.parse(g.group(1)!)) ?? '');

  /// Routes every debugPrint through [redact] and keeps a short ring buffer.
  static void install() {
    final original = debugPrint;
    debugPrint = (String? message, {int? wrapWidth}) {
      if (message == null) return;
      final safe = redact(message);
      _buffer.add(safe);
      if (_buffer.length > 200) _buffer.removeAt(0);
      if (!kReleaseMode) original(safe, wrapWidth: wrapWidth);
    };
  }
}
