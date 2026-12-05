import 'package:eventos_visitor/features/wallet/domain/wallet.dart';
import 'package:flutter_test/flutter_test.dart';

void main() {
  test('an open top-up exposes the checkout url of the payment', () {
    final topup = PreparedTopup.fromJson({
      'id': '0190a8b0-0000-7000-8000-000000000001',
      'amount': 2500,
      'currency': 'EUR',
      'status': 'pending',
      'expires_at': '2027-07-01T12:30:00Z',
      'failure_reason': null,
      'payment': {
        'id': '0190a8b0-0000-7000-8000-000000000002',
        'provider': 'sandbox',
        'status': 'pending',
        'checkout_url': 'https://api.example.test/sandbox/checkout/sbx_pay_abc',
        'payment_method': null,
      },
    });

    expect(topup.isOpen, isTrue);
    expect(topup.succeeded, isFalse);
    expect(topup.checkoutUrl, endsWith('sbx_pay_abc'));
  });

  test('a finished top-up has no checkout url', () {
    final failed = PreparedTopup.fromJson({
      'id': 'x',
      'amount': 1000,
      'currency': 'EUR',
      'status': 'failed',
      'failure_reason': 'card_declined',
      'payment': {'status': 'failed', 'checkout_url': null},
    });
    expect(failed.isOpen, isFalse);
    expect(failed.failureReason, 'card_declined');
    expect(failed.checkoutUrl, isNull);

    // Older servers answered without a payment.
    final legacy = PreparedTopup.fromJson({
      'id': 'y',
      'amount': 1000,
      'currency': 'EUR',
      'status': 'prepared',
      'payment': null,
    });
    expect(legacy.checkoutUrl, isNull);
  });
}
