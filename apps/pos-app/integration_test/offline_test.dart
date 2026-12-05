// Integration test: offline transactions. The internet (Local Server ⇄ cloud) and the LAN
// (POS ⇄ Local Server) are cut by the test environment's proxies
// (apps/local-server/tool/pos_test_env.dart).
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

  Future<int> sell(WidgetTester tester, int wallet, {int qty = 1}) async {
    await pumpUntil(tester, find.byKey(const Key('checkout')));
    await tester.pump(const Duration(milliseconds: 600)); // page transition done
    final product = pos.state(tester).catalog!.products.first;
    for (var i = 0; i < qty; i++) {
      await tester.tap(find.byKey(Key('product-${product.product}')));
    }
    await tester.pump();
    await tester.tap(find.byKey(const Key('checkout')));
    await pos.scan(tester, await env.qr(wallet));
    return product.each * qty;
  }

  Future<void> openHistory(WidgetTester tester) async {
    await tester.tap(find.byKey(const Key('menu')));
    await tester.pump(const Duration(milliseconds: 400));
    await tester.tap(find.text('Transactiehistoriek'));
    await pumpUntil(tester, find.text('Transactiehistoriek'));
  }

  testWidgets('setup and sign-in', (tester) async {
    await pos.launch(tester);
    await pos.enroll(tester, env);
    await pos.signIn(tester, env.staff);
    await pumpUntil(tester, find.byKey(const Key('checkout')));
    await pumpUntil(tester, find.text('Online'));
  });

  testWidgets('no internet: the Local Server authorizes within the offline budget, the POS shows offline mode and what is not synced yet', (tester) async {
    await pos.launch(tester);
    await pumpUntil(tester, find.text('Online'));
    await env.internet('down');
    await pumpUntil(tester, find.textContaining('Offline modus'));

    final first = await sell(tester, 0, qty: 2);
    await pumpUntil(tester, find.byKey(const Key('result-approved')));
    expect(textOf(tester, find.byKey(const Key('result-amount'))), money(first));
    expect(pos.feedback.played.last, FeedbackKind.approved);
    await tester.tap(find.byKey(const Key('next-sale')));

    await sell(tester, 1);
    await pumpUntil(tester, find.byKey(const Key('result-approved')));
    await tester.tap(find.byKey(const Key('next-sale')));
    await pumpUntil(tester, find.text('2 niet gesynchroniseerd'));
    expect((await env.state())['pending'], 2);

    await openHistory(tester);
    await pumpUntil(tester, find.text('wacht op sync'));
    expect(find.text('wacht op sync'), findsNWidgets(2));
    await back(tester);

    // Internet back: the Local Server pushes the offline transactions, the POS sees them synced.
    await env.internet('up');
    await pumpUntil(tester, find.text('alles gesynchroniseerd'), timeout: const Duration(seconds: 45));
    await pumpUntil(tester, find.text('Online'));
    await openHistory(tester);
    await pumpUntil(tester, find.text('in de cloud'));
    expect(find.text('wacht op sync'), findsNothing);
    await back(tester);
  });

  testWidgets('a cashier signs in with the kassa-PIN without internet', (tester) async {
    await pos.launch(tester);
    await pumpUntil(tester, find.byKey(const Key('checkout')));
    await env.internet('down');
    await pumpUntil(tester, find.textContaining('Offline modus'));
    await tester.tap(find.byKey(const Key('menu')));
    await tester.pump(const Duration(milliseconds: 400));
    await tester.tap(find.text('Afmelden'));
    await pos.signIn(tester, env.staff);
    await pumpUntil(tester, find.byKey(const Key('checkout')));
    await sell(tester, 0);
    await pumpUntil(tester, find.byKey(const Key('result-approved')));
    await tester.tap(find.byKey(const Key('next-sale')));
    await pumpUntil(tester, find.byKey(const Key('checkout')));
  });

  testWidgets('no Local Server: the POS says so, checkout is impossible, nothing is charged; it recovers on its own', (tester) async {
    await pos.launch(tester);
    await pumpUntil(tester, find.byKey(const Key('checkout')));
    final product = pos.state(tester).catalog!.products.first;
    await tester.tap(find.byKey(Key('product-${product.product}')));
    await tester.pump();
    final before = await env.state();

    await env.lan('down');
    await pumpUntil(tester, find.textContaining('Geen verbinding met de Local Server'));
    expect(tester.widget<ButtonStyleButton>(find.byKey(const Key('checkout'))).onPressed, isNull, reason: 'no fallback: no payment without the Local Server');
    // The local catalog keeps the grid usable.
    expect(find.byKey(Key('product-${product.product}')), findsOneWidget);

    await env.lan('up');
    await pumpUntil(tester, find.text('Online'));
    expect(tester.widget<ButtonStyleButton>(find.byKey(const Key('checkout'))).onPressed, isNotNull);
    expect((await env.state())['authorized'], before['authorized']);
    pos.controller(tester).clearCart();
  });

  testWidgets('every offline transaction reaches the cloud exactly once', (tester) async {
    await pos.launch(tester);
    await pumpUntil(tester, find.byKey(const Key('checkout')));
    await env.synced();
    final approved = pos.controller(tester).history().where((t) => t.approved).toList();
    await openHistory(tester);
    await pumpUntil(tester, find.text('in de cloud'));
    await pumpWhile(tester, () => find.text('wacht op sync').evaluate().isNotEmpty, what: 'all synced');
    expect(find.text('in de cloud'), findsNWidgets(approved.length));
    expect((await env.state())['pending'], 0);
  });
}
