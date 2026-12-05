import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:go_router/go_router.dart';
import 'package:material_ui/material_ui.dart';

import 'core/pos_controller.dart';
import 'core/theme.dart';
import 'features/history/history_screen.dart';
import 'features/lock/lock_screen.dart';
import 'features/pay/pay_screen.dart';
import 'features/recovery/recovery_screen.dart';
import 'features/sell/sell_screen.dart';
import 'features/setup/device_screen.dart';
import 'features/setup/setup_screen.dart';
import 'features/staff/staff_login_screen.dart';

const _gates = {'/loading', '/setup', '/key-missing', '/recovery', '/login', '/lock'};

final routerProvider = Provider<GoRouter>((ref) {
  final phase = ValueNotifier(ref.read(posControllerProvider).phase);
  ref.listen(posControllerProvider.select((s) => s.phase), (_, next) => phase.value = next);
  ref.onDispose(phase.dispose);
  return GoRouter(
    initialLocation: '/loading',
    refreshListenable: phase,
    redirect: (context, state) {
      final here = state.matchedLocation;
      final gate = switch (phase.value) {
        Phase.loading => '/loading',
        Phase.setup => '/setup',
        Phase.keyMissing => '/key-missing',
        Phase.recovery => '/recovery',
        Phase.login => here == '/device' ? null : '/login',
        Phase.locked => '/lock',
        Phase.ready => _gates.contains(here) ? '/sell' : null,
      };
      return gate == here ? null : gate;
    },
    routes: [
      GoRoute(
        path: '/loading',
        builder: (_, _) => const Scaffold(body: Center(child: CircularProgressIndicator())),
      ),
      GoRoute(path: '/setup', builder: (_, _) => const SetupScreen()),
      GoRoute(path: '/key-missing', builder: (_, _) => const KeyMissingScreen()),
      GoRoute(path: '/recovery', builder: (_, _) => const RecoveryScreen()),
      GoRoute(path: '/login', builder: (_, _) => const StaffLoginScreen()),
      GoRoute(path: '/lock', builder: (_, _) => const LockScreen()),
      GoRoute(path: '/sell', builder: (_, _) => const SellScreen()),
      GoRoute(path: '/pay', builder: (_, _) => const PayScreen()),
      GoRoute(path: '/history', builder: (_, _) => const HistoryScreen()),
      GoRoute(path: '/device', builder: (_, _) => const DeviceScreen()),
    ],
  );
});

class PosApp extends ConsumerStatefulWidget {
  const PosApp({super.key});

  @override
  ConsumerState<PosApp> createState() => _PosAppState();
}

class _PosAppState extends ConsumerState<PosApp> with WidgetsBindingObserver {
  @override
  void initState() {
    super.initState();
    WidgetsBinding.instance.addObserver(this);
    Future.microtask(ref.read(posControllerProvider.notifier).start);
  }

  @override
  void dispose() {
    WidgetsBinding.instance.removeObserver(this);
    super.dispose();
  }

  /// Locks as soon as the app leaves the screen (another app, home button, screen off).
  @override
  void didChangeAppLifecycleState(AppLifecycleState state) {
    final pos = ref.read(posControllerProvider.notifier);
    if (state == AppLifecycleState.paused || state == AppLifecycleState.hidden) pos.lock();
    if (state == AppLifecycleState.resumed && pos.enrolled) pos.refreshStatus();
  }

  @override
  Widget build(BuildContext context) => Listener(
    behavior: HitTestBehavior.translucent,
    onPointerDown: (_) => ref.read(posControllerProvider.notifier).touch(),
    child: MaterialApp.router(
      title: 'EventOS Kassa',
      debugShowCheckedModeBanner: false,
      theme: posTheme(),
      routerConfig: ref.watch(routerProvider),
      locale: const Locale('nl', 'BE'),
      supportedLocales: const [Locale('nl', 'BE'), Locale('fr', 'BE'), Locale('en')],
      localizationsDelegates: GlobalMaterialLocalizations.delegates,
    ),
  );
}
