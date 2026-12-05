import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:flutter_riverpod/misc.dart' show Override;
import 'package:material_ui/material_ui.dart';

import 'core/providers.dart';
import 'core/router/app_router.dart';
import 'core/theme/brand_theme.dart';
import 'features/auth/application/auth_controller.dart';
import 'features/experience/application/experience_providers.dart';
import 'features/experience/application/experience_sync.dart';
import 'l10n/delegates.dart';
import 'l10n/generated/app_localizations.dart';

final messengerKey = GlobalKey<ScaffoldMessengerState>();

class EventOSApp extends ConsumerWidget {
  const EventOSApp({super.key});

  @override
  Widget build(BuildContext context, WidgetRef ref) {
    final brand = ref.watch(appBrandProvider);
    return MaterialApp.router(
      scaffoldMessengerKey: messengerKey,
      builder: (context, child) => ExperienceSync(
        messengerKey: messengerKey,
        child: child ?? const SizedBox.shrink(),
      ),
      onGenerateTitle: (context) => brand.name ?? 'EventOS',
      debugShowCheckedModeBanner: false,
      theme: buildTheme(brand, Brightness.light),
      darkTheme: buildTheme(brand, Brightness.dark),
      routerConfig: ref.watch(routerProvider),
      // Follows the device language (nl, en, fr); other languages get Dutch. Content
      // texts use the same language, with the event's default language as fallback.
      supportedLocales: AppLocalizations.supportedLocales,
      localeResolutionCallback: (device, supported) =>
          supported
              .where((l) => l.languageCode == device?.languageCode)
              .firstOrNull ??
          const Locale('nl'),
      localizationsDelegates: appLocalizationsDelegates,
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
