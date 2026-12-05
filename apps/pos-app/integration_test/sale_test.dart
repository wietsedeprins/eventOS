// Integration test: a sale on the POS against the real backend and Local Server
// (apps/local-server/tool/pos_test_env.dart must be running).
import 'package:eventos_pos/core/catalog.dart';
import 'package:eventos_pos/core/feedback.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:integration_test/integration_test.dart';
import 'package:material_ui/material_ui.dart';

import 'support/pos_harness.dart';

void main() {
  IntegrationTestWidgetsFlutterBinding.ensureInitialized();

  late TestEnv env;
  final pos = PosHarness();

  setUpAll(() async {
    env = await TestEnv.connect();
    await env.heal();
  });
  tearDown(() => env.heal());
  tearDownAll(pos.dispose);

  testWidgets('setup, cashier sign-in, terminal identification', (tester) async {
    await pos.launch(tester);
    await pos.enroll(tester, env);
    // Only staff with rights on this point of sale are offered.
    expect(find.byKey(Key('staff-${env.otherStaff['user']}')), findsNothing);
    await pos.signIn(tester, env.staff);
    await pumpUntil(tester, find.byKey(const Key('checkout')));
    expect(textOf(tester, find.byKey(const Key('terminal-id'))), contains('Hoofdbar'));
    expect(textOf(tester, find.byKey(const Key('staff-name'))), env.staff['name']);
    expect(pos.vault.values.values.single, startsWith('-----BEGIN'), reason: 'device key in the keystore');
  });

  testWidgets('sale: categories, products, cart, amount, QR, approved with sound, history and sync', (tester) async {
    await pos.launch(tester);
    await pumpUntil(tester, find.byKey(const Key('checkout')));
    final catalog = pos.state(tester).catalog!;
    final a = catalog.products[0];
    final b = catalog.products[1];

    if (catalog.categories.isNotEmpty && a.category != null) {
      await tester.tap(find.byKey(Key('category-${a.category}')));
      await tester.pump();
      expect(find.byKey(Key('product-${a.product}')), findsOneWidget);
      for (final other in catalog.products.where((p) => p.category != a.category)) {
        expect(find.byKey(Key('product-${other.product}')), findsNothing);
      }
      await tester.tap(find.byKey(const Key('category-*')));
      await tester.pump();
    }

    await tester.tap(find.byKey(Key('product-${a.product}')));
    await tester.tap(find.byKey(Key('product-${a.product}')));
    await tester.tap(find.byKey(Key('product-${b.product}')));
    await tester.pump();
    final total = 2 * a.each + b.each;
    expect(textOf(tester, find.byKey(const Key('cart-total'))), 'Afrekenen  ${money(total)}');

    final before = await env.state();
    await tester.tap(find.byKey(const Key('checkout')));
    await pumpUntil(tester, find.byKey(const Key('pay-amount')));
    expect(textOf(tester, find.byKey(const Key('pay-amount'))), money(total));

    await pos.scan(tester, await env.qr(0));
    await pumpUntil(tester, find.byKey(const Key('result-approved')));
    expect(find.text('BETAALD'), findsOneWidget);
    expect(textOf(tester, find.byKey(const Key('result-amount'))), money(total));
    expect(pos.feedback.played, [FeedbackKind.scanned, FeedbackKind.approved]);
    expect((await env.state())['authorized'], (before['authorized'] as int) + 1);

    await tester.tap(find.byKey(const Key('next-sale')));
    await pumpUntil(tester, find.byKey(const Key('checkout')));
    expect(pos.state(tester).cart.isEmpty, isTrue, reason: 'next customer starts with an empty cart');

    await env.synced();
    await tester.tap(find.byKey(const Key('menu')));
    await tester.pump(const Duration(milliseconds: 400));
    await tester.tap(find.text('Transactiehistoriek'));
    await pumpUntil(tester, find.textContaining('${money(total)} · Betaald'));
    await pumpUntil(tester, find.text('in de cloud'));
    await back(tester);
    await pumpUntil(tester, find.byKey(const Key('checkout')));
  });

  testWidgets('declined: insufficient balance shows NIET BETAALD, the reason and the declined sound; the cart is kept', (tester) async {
    pos.feedback.played.clear();
    await pos.launch(tester);
    await pumpUntil(tester, find.byKey(const Key('checkout')));
    final product = pos.state(tester).catalog!.products.first;
    final n = 400 ~/ product.each + 1; // wallet 2 holds € 4
    for (var i = 0; i < n; i++) {
      await tester.tap(find.byKey(Key('product-${product.product}')));
    }
    await tester.pump();
    await tester.tap(find.byKey(const Key('checkout')));
    await pos.scan(tester, await env.qr(2));
    await pumpUntil(tester, find.byKey(const Key('result-declined')));
    expect(find.text('NIET BETAALD'), findsOneWidget);
    expect(textOf(tester, find.byKey(const Key('result-reason'))), contains('Onvoldoende saldo'));
    expect(pos.feedback.played.last, FeedbackKind.declined);
    await tester.tap(find.byKey(const Key('back-to-cart')));
    await pumpUntil(tester, find.byKey(const Key('checkout')));
    expect(pos.state(tester).cart.count, n);
  });

  testWidgets('the cart survives an app crash', (tester) async {
    await pos.launch(tester);
    await pumpUntil(tester, find.byKey(const Key('checkout')));
    final count = pos.state(tester).cart.count;
    expect(count, greaterThan(0));
    await pos.kill(tester);
    await pos.launch(tester);
    await pumpUntil(tester, find.byKey(const Key('checkout')));
    expect(pos.state(tester).cart.count, count);
    pos.controller(tester).clearCart();
  });

  testWidgets('app lock: locks on request, a wrong PIN is refused, the cashier PIN unlocks', (tester) async {
    await pos.launch(tester);
    await pumpUntil(tester, find.byKey(const Key('checkout')));
    await tester.tap(find.byKey(const Key('menu')));
    await tester.pump(const Duration(milliseconds: 400));
    await tester.tap(find.text('Vergrendelen'));
    await pumpUntil(tester, find.byKey(const Key('lock-screen')));
    await pos.typePin(tester, '417263');
    await pumpUntil(tester, find.textContaining('Foute PIN'));
    expect(find.byKey(const Key('lock-screen')), findsOneWidget);
    await pos.typePin(tester, env.staff['pin'] as String);
    await pumpUntil(tester, find.byKey(const Key('checkout')));
  });

  testWidgets('app crash during a payment: after restart the payment is recovered, charged once', (tester) async {
    await pos.launch(tester);
    await pumpUntil(tester, find.byKey(const Key('checkout')));
    final product = pos.state(tester).catalog!.products.first;
    await tester.tap(find.byKey(Key('product-${product.product}')));
    await tester.pump();
    await tester.tap(find.byKey(const Key('checkout')));
    final before = await env.state();

    await env.lan('dropResponses'); // the Local Server authorizes, the answer never arrives
    await pos.scan(tester, await env.qr(1));
    await pumpUntil(tester, find.byKey(const Key('result-unknown')));
    expect(find.text('GEEN ANTWOORD'), findsOneWidget);
    await env.lan('up');

    await pos.kill(tester); // the app dies before the cashier chose
    await pos.launch(tester);
    await pumpUntil(tester, find.byKey(const Key('recovery-screen')));
    expect(textOf(tester, find.byKey(const Key('recovery-amount'))), money(product.each));
    await tester.tap(find.byKey(const Key('recovery-retry')));
    await pumpUntil(tester, find.byKey(const Key('checkout')));

    expect((await env.state())['authorized'], (before['authorized'] as int) + 1, reason: 'one authorization, not two');
    final last = pos.controller(tester).history().first;
    expect(last.approved, isTrue);
    expect(pos.state(tester).cart.isEmpty, isTrue);
  });
}
