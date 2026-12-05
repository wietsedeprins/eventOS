import 'package:eventos_offline/eventos_offline.dart';
import 'package:test/test.dart';

void main() {
  test('ES256 round trip through PEM, and a different key fails', () {
    final key = Es256.generate();
    final restored = Es256.fromPem(key.privateKeyPem);
    final sig = restored.sign('hallo');
    expect(Es256.verify(key.publicKeyPem, 'hallo', sig), isTrue);
    expect(Es256.verify(Es256.generate().publicKeyPem, 'hallo', sig), isFalse);
    expect(Es256.verify(key.publicKeyPem, 'hallo', 'not-a-signature'), isFalse);
    expect(key.csr('pos').contains('BEGIN CERTIFICATE REQUEST'), isTrue);
  });

  test('UUIDv7 is time ordered and well formed', () {
    final a = uuidV7(DateTime.utc(2027, 7, 10));
    final b = uuidV7(DateTime.utc(2027, 7, 11));
    expect(isUuid(a), isTrue);
    expect(a[14], '7');
    expect(a.compareTo(b) < 0, isTrue);
  });

  test('protocol timestamps', () {
    final t = DateTime.utc(2027, 7, 10, 18, 30, 0, 250);
    expect(protocolTime(t), '2027-07-10T18:30:00.250Z');
    expect(parseProtocolTime('2027-07-10T18:30:00.250Z'), t);
    expect(parseProtocolTime('2027-07-10 18:30:00'), isNull);
  });

  test('half-to-even rounding', () {
    expect(SaleCalculator.roundHalfEven(5, 2), 2);
    expect(SaleCalculator.roundHalfEven(7, 2), 4);
    expect(SaleCalculator.vatFor(121, '21'), 21);
  });
}
