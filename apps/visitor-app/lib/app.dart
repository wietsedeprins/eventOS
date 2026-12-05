import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:flutter_riverpod/misc.dart' show Override;
import 'package:material_ui/material_ui.dart';

import 'core/providers.dart';
import 'core/router/app_router.dart';
import 'core/theme/brand_theme.dart';
import 'features/auth/application/auth_controller.dart';
import 'features/events/application/events_providers.dart';

class EventOSApp extends ConsumerWidget {
  const EventOSApp({super.key});

  @override
  Widget build(BuildContext context, WidgetRef ref) {
    final brand = ref.watch(brandProvider);
    return MaterialApp.router(
      title: 'EventOS',
      debugShowCheckedModeBanner: false,
      theme: buildTheme(brand, Brightness.light),
      darkTheme: buildTheme(brand, Brightness.dark),
      routerConfig: ref.watch(routerProvider),
      locale: const Locale('nl', 'BE'),
      supportedLocales: const [
        Locale('nl', 'BE'),
        Locale('fr', 'BE'),
        Locale('en'),
      ],
      localizationsDelegates: GlobalMaterialLocalizations.delegates,
    );
  }
}

/// Wires the auth interceptor's "session expired" callback to the auth controller.
List<Override> sessionOverrides() => [
  sessionExpiredProvider.overrideWith(
    (ref) =>
        () => ref.read(authControllerProvider.notifier).sessionExpired(),
  ),
];
