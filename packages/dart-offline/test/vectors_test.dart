import 'dart:convert';
import 'dart:io';

import 'package:eventos_offline/eventos_offline.dart';
import 'package:test/test.dart';

Map<String, dynamic> _vector(String name) => jsonDecode(File('../../docs/test-vectors/$name').readAsStringSync()) as Map<String, dynamic>;

void main() {
  group('offline-v2.json (shared with the backend)', () {
    final v = _vector('offline-v2.json');
    final record = v['record'] as Map<String, dynamic>;

    test('verifies the PHP-made ES256 signatures and refuses tampering', () {
      expect(Es256.verify(v['device_public_key'] as String, record['device_payload'] as String, record['device_signature'] as String), isTrue);
      expect(Es256.verify(v['server_public_key'] as String, record['server_payload'] as String, record['server_signature'] as String), isTrue);
      final tampered = (record['device_payload'] as String).replaceFirst('"qty":2', '"qty":3');
      expect(Es256.verify(v['device_public_key'] as String, tampered, record['device_signature'] as String), isFalse);
      expect(Es256.verify(v['server_public_key'] as String, record['device_payload'] as String, record['device_signature'] as String), isFalse,
          reason: 'wrong key');
    });

    test('its own signature over the same payload is in the vector for PHP to verify', () {
      final signed = v['dart_signed'] as Map<String, dynamic>;
      expect(Es256.verify(signed['public_key'] as String, signed['message'] as String, signed['signature'] as String), isTrue);
    });

    test('re-encodes the payloads byte for byte and computes the chain hashes', () {
      final request = PaymentRequest.parse(record['device_payload'] as String)!;
      expect(request.encode(), record['device_payload']);
      expect(Authorization.parse(record['server_payload'] as String)!.encode(), record['server_payload']);
      expect(sha256Hex(record['device_payload'] as String), v['request_hash']);
      expect(sha256Hex(record['server_payload'] as String), v['record_hash']);
    });

    test('prices the receipt like the backend (VAT half-even, deposits without VAT)', () {
      final request = PaymentRequest.parse(record['device_payload'] as String)!;
      final totals = SaleCalculator.compute([for (final l in request.lines) SaleLine(quantity: l.qty, unitPrice: l.unit, vatRate: l.vat, deposit: l.deposit)]);
      final expected = v['totals'] as Map<String, dynamic>;
      expect([totals.amount, totals.net, totals.vat, totals.deposit], [expected['amount'], expected['net'], expected['vat'], expected['deposit']]);
      expect(totals.amount, request.amount);
    });

    test('the QR inside the request verifies with the medium secret at payment time', () {
      final request = PaymentRequest.parse(record['device_payload'] as String)!;
      final qr = v['qr'] as Map<String, dynamic>;
      expect(QrCode.verify(request.qr, qr['medium'] as String, qr['secret'] as String, qr['unix_time'] as int), isTrue);
      expect(QrCode.verify(request.qr, qr['medium'] as String, qr['secret'] as String, (qr['unix_time'] as int) + 120), isFalse, reason: 'outside ±1 step');
    });
  });

  test('qr-eos1.json: same codes as the backend and the visitor app', () {
    final v = _vector('qr-eos1.json');
    for (final vector in v['vectors'] as List) {
      final m = vector as Map<String, dynamic>;
      expect(QrCode.generate(v['medium_id'] as String, v['secret'] as String, m['step'] as int), m['code']);
    }
  });

  test('snapshot-ed25519.json: verifies platform signatures', () async {
    final v = _vector('snapshot-ed25519.json');
    final key = base64.encode(base64UrlDecodeNoPad(v['public_key'] as String));
    final verifier = PlatformVerifier(key);
    expect(await verifier.verify(v['data'] as String, v['signature'] as String), isTrue);
    expect(await verifier.verify((v['data'] as String).replaceFirst('3200', '3201'), v['signature'] as String), isFalse);
  });
}
