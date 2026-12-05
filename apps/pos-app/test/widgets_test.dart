import 'package:eventos_offline/eventos_offline.dart';
import 'package:eventos_pos/core/catalog.dart';
import 'package:eventos_pos/core/theme.dart';
import 'package:eventos_pos/features/pay/payment_result.dart';
import 'package:eventos_pos/shared/widgets.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:material_ui/material_ui.dart';

void main() {
  Widget app(Widget child) => MaterialApp(
    theme: posTheme(),
    home: Scaffold(body: child),
  );

  testWidgets('PIN pad: six digits complete the PIN, which is never shown; backspace and clear work', (tester) async {
    final pins = <String>[];
    await tester.pumpWidget(app(Center(child: PinPad(onComplete: (pin) async => pins.add(pin)))));
    for (final d in '24'.split('')) {
      await tester.tap(find.byKey(Key('pin-$d')));
    }
    await tester.tap(find.byKey(const Key('pin-⌫')));
    await tester.tap(find.byKey(const Key('pin-C')));
    for (final d in '246810'.split('')) {
      await tester.tap(find.byKey(Key('pin-$d')));
      await tester.pump();
      expect(find.text('246810'), findsNothing);
    }
    expect(pins, ['246810']);
  });

  testWidgets('touch targets are at least 48 dp, PIN keys much larger', (tester) async {
    await tester.pumpWidget(app(Center(child: PinPad(onComplete: (_) async {}))));
    final size = tester.getSize(find.byKey(const Key('pin-5')));
    expect(size.width, greaterThanOrEqualTo(64));
    expect(size.height, greaterThanOrEqualTo(48));
    await expectLater(tester, meetsGuideline(androidTapTargetGuideline));
  });

  testWidgets('payment result: approved, declined with the reason, unknown is never shown as paid', (tester) async {
    await tester.pumpWidget(app(const PaymentResultView(status: PaymentStatus.approved, amount: 700)));
    expect(find.text('BETAALD'), findsOneWidget);
    expect(find.text(money(700)), findsOneWidget);

    await tester.pumpWidget(app(const PaymentResultView(status: PaymentStatus.declined, amount: 700, code: DeclineCode.insufficientOfflineBudget)));
    expect(find.text('NIET BETAALD'), findsOneWidget);
    expect(find.textContaining('Onvoldoende saldo'), findsOneWidget);

    await tester.pumpWidget(app(const PaymentResultView(status: PaymentStatus.unknown, amount: 700)));
    expect(find.text('GEEN ANTWOORD'), findsOneWidget);
    expect(find.textContaining('NIET betaald'), findsOneWidget);
    expect(find.text('BETAALD'), findsNothing);
  });

  test('every decline code has a cashier-friendly reason', () {
    for (final code in [
      DeclineCode.invalidQr,
      DeclineCode.noOfflineBudget,
      DeclineCode.insufficientOfflineBudget,
      DeclineCode.limitTransaction,
      DeclineCode.limitWallet,
      DeclineCode.limitTerminal,
      DeclineCode.offlineTooLong,
      DeclineCode.deviceRevoked,
      DeclineCode.terminalInactive,
      DeclineCode.staffNotSignedIn,
      DeclineCode.staffNotAllowed,
    ]) {
      expect(declineReason(code), isNot(startsWith('Geweigerd')), reason: code);
    }
  });
}
