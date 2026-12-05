import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:go_router/go_router.dart';
import 'package:material_ui/material_ui.dart';

import '../../features/auth/application/auth_controller.dart';
import '../../features/auth/presentation/login_page.dart';
import '../../features/auth/presentation/password_reset_pages.dart';
import '../../features/auth/presentation/profile_page.dart';
import '../../features/auth/presentation/register_page.dart';
import '../../features/events/presentation/event_detail_page.dart';
import '../../features/events/presentation/events_page.dart';
import '../../features/qr/presentation/qr_page.dart';
import '../../features/wallet/presentation/topup_page.dart';
import '../../features/wallet/presentation/transactions_page.dart';
import '../../features/wallet/presentation/wallet_page.dart';

/// Routes that work without an account (the event catalogue is public).
const publicRoutes = {
  '/login',
  '/register',
  '/forgot-password',
  '/reset-password',
  '/events',
};

bool isPublicLocation(String path) =>
    publicRoutes.contains(path) || path.startsWith('/events/');

/// Redirect logic, separate for testing.
String? authRedirect({
  required bool loading,
  required bool signedIn,
  required String path,
}) {
  if (loading) return path == '/splash' ? null : '/splash';
  if (!signedIn) return isPublicLocation(path) ? null : '/login';
  if (path == '/splash' || path == '/login' || path == '/register') return '/';
  return null;
}

final routerProvider = Provider<GoRouter>((ref) {
  final refresh = ValueNotifier<int>(0);
  ref.listen(authControllerProvider, (_, _) => refresh.value++);
  ref.onDispose(refresh.dispose);

  return GoRouter(
    initialLocation: '/',
    refreshListenable: refresh,
    redirect: (context, state) {
      final auth = ref.read(authControllerProvider);
      final target = authRedirect(
        loading: auth.isLoading && !auth.hasValue,
        signedIn: auth.value != null,
        path: state.uri.path,
      );
      // Keep deep-link query parameters (reset-password token) intact.
      return target == state.uri.path ? null : target;
    },
    routes: [
      GoRoute(
        path: '/splash',
        builder: (_, _) =>
            const Scaffold(body: Center(child: CircularProgressIndicator())),
      ),
      GoRoute(path: '/login', builder: (_, _) => const LoginPage()),
      GoRoute(path: '/register', builder: (_, _) => const RegisterPage()),
      GoRoute(
        path: '/forgot-password',
        builder: (_, _) => const ForgotPasswordPage(),
      ),
      GoRoute(
        path: '/reset-password',
        builder: (_, state) => ResetPasswordPage(
          email: state.uri.queryParameters['email'],
          token: state.uri.queryParameters['token'],
        ),
      ),
      StatefulShellRoute.indexedStack(
        builder: (context, state, shell) => _HomeShell(shell: shell),
        branches: [
          StatefulShellBranch(
            routes: [GoRoute(path: '/', builder: (_, _) => const WalletPage())],
          ),
          StatefulShellBranch(
            routes: [
              GoRoute(
                path: '/events',
                builder: (_, _) => const EventsPage(),
                routes: [
                  GoRoute(
                    path: ':id',
                    builder: (_, state) =>
                        EventDetailPage(eventId: state.pathParameters['id']!),
                  ),
                ],
              ),
            ],
          ),
          StatefulShellBranch(
            routes: [
              GoRoute(path: '/profile', builder: (_, _) => const ProfilePage()),
            ],
          ),
        ],
      ),
      GoRoute(
        path: '/wallet/:id/qr',
        builder: (_, state) => QrPage(walletId: state.pathParameters['id']!),
      ),
      GoRoute(
        path: '/wallet/:id/transactions',
        builder: (_, state) =>
            TransactionsPage(walletId: state.pathParameters['id']!),
      ),
      GoRoute(
        path: '/wallet/:id/topup',
        builder: (_, state) => TopupPage(walletId: state.pathParameters['id']!),
      ),
    ],
  );
});

class _HomeShell extends ConsumerWidget {
  const _HomeShell({required this.shell});

  final StatefulNavigationShell shell;

  @override
  Widget build(BuildContext context, WidgetRef ref) {
    final signedIn = ref.watch(authControllerProvider).value != null;
    return Scaffold(
      body: shell,
      bottomNavigationBar: NavigationBar(
        selectedIndex: shell.currentIndex,
        onDestinationSelected: (i) {
          if (!signedIn && i != 1) {
            context.go('/login');
            return;
          }
          shell.goBranch(i, initialLocation: i == shell.currentIndex);
        },
        destinations: const [
          NavigationDestination(
            icon: Icon(Icons.account_balance_wallet_outlined),
            selectedIcon: Icon(Icons.account_balance_wallet),
            label: 'Wallet',
          ),
          NavigationDestination(
            icon: Icon(Icons.event_outlined),
            selectedIcon: Icon(Icons.event),
            label: 'Evenementen',
          ),
          NavigationDestination(
            icon: Icon(Icons.person_outline),
            selectedIcon: Icon(Icons.person),
            label: 'Profiel',
          ),
        ],
      ),
    );
  }
}
