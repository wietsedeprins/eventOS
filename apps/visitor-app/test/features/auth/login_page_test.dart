import 'package:eventos_visitor/core/providers.dart';
import 'package:eventos_visitor/core/storage/secure_store.dart';
import 'package:eventos_visitor/features/auth/presentation/login_page.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:material_ui/material_ui.dart';

void main() {
  testWidgets('login form validates input before calling the API', (
    tester,
  ) async {
    await tester.pumpWidget(
      ProviderScope(
        overrides: [secureStoreProvider.overrideWithValue(MemorySecureStore())],
        child: const MaterialApp(home: LoginPage()),
      ),
    );

    await tester.tap(find.byKey(const Key('login-submit')));
    await tester.pump();
    expect(find.text('Vul je e-mailadres in.'), findsOneWidget);
    expect(find.text('Vul je wachtwoord in.'), findsOneWidget);

    await tester.enterText(find.byKey(const Key('login-email')), 'geen-email');
    await tester.tap(find.byKey(const Key('login-submit')));
    await tester.pump();
    expect(find.text('Dit is geen geldig e-mailadres.'), findsOneWidget);
  });
}
