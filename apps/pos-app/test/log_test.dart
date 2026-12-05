import 'package:eventos_pos/core/log.dart';
import 'package:flutter/foundation.dart';
import 'package:flutter_test/flutter_test.dart';

void main() {
  test('wallet QR codes, tokens, PINs, amounts, keys and PIN hashes never reach a log line', () {
    const qr = 'EOS1:01a24544-e146-7d89-97ff-97ab671d822a:59881949:Zhp7W3zqkjru18xcJ3GMaA';
    final samples = {
      'scanned $qr at bar': qr,
      'Authorization: Bearer 12|abcDEF123456_secret': '12|abcDEF123456_secret',
      '{"staff":"x","pin":"246810"}': '246810',
      '{"amount":1250,"currency":"EUR"}': '1250',
      'paid € 12,50 at the bar': '12,50',
      'total 7.00 EUR': '7.00',
      'pin=246810&x=1': '246810',
      '-----BEGIN EC PRIVATE KEY-----\nMHcCAQEEIBYr\n-----END EC PRIVATE KEY-----': 'MHcCAQEEIBYr',
      r'hash $2y$10$abcdefghijklmnopqrstuuJ8hQ0Ahw0yN0z8d1V1Yp7vZ9T7H0nC2 leaked': r'$2y$10$',
    };
    for (final entry in samples.entries) {
      final out = PosLog.redact(entry.key);
      expect(out, isNot(contains(entry.value)), reason: out);
    }
    // Opaque ids stay, so support can follow a transaction.
    expect(PosLog.redact('payment.approved {tx: 01a2454c-8e1c-7995-b03d-56eef40f4255}'), contains('01a2454c-8e1c-7995-b03d-56eef40f4255'));
  });

  test('structured fields with sensitive names are dropped, and debugPrint is redacted', () {
    final lines = <String>[];
    final original = debugPrint;
    debugPrint = (String? m, {int? wrapWidth}) => lines.add(m ?? '');
    PosLog.install(); // wraps the capturing printer
    addTearDown(() => debugPrint = original);

    PosLog.info('payment.approved', {'tx': 'tx-1', 'amount': 350, 'qr': 'EOS1:x', 'wallet': 'w-1', 'pin': '246810'});
    debugPrint('framework error while handling EOS1:01a24544-e146-7d89-97ff-97ab671d822a:1:Zhp7W3zqkjru18xcJ3GMaA');
    final all = PosLog.recent.join('\n');
    expect(all, contains('tx-1'));
    for (final secret in ['350', 'EOS1:x', 'w-1', '246810', 'Zhp7W3zqkjru18xcJ3GMaA']) {
      expect(all, isNot(contains(secret)));
    }
  });
}
