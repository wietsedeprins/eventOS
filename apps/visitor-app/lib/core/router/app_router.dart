import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:go_router/go_router.dart';
import 'package:material_ui/material_ui.dart';

import '../../features/auth/application/auth_controller.dart';
import '../providers.dart';
import '../../features/auth/presentation/login_page.dart';
import '../../features/auth/presentation/password_reset_pages.dart';
import '../../features/auth/presentation/profile_page.dart';
import '../../features/auth/presentation/register_page.dart';
import '../../features/events/presentation/event_detail_page.dart';
import '../../features/events/presentation/events_page.dart';
import '../../features/experience/presentation/artist_page.dart';
import '../../features/experience/presentation/info_page.dart';
import '../../features/experience/presentation/news_page.dart';
import '../../features/experience/presentation/program_page.dart';
import '../../l10n/generated/app_localizations.dart';
import '../../features/qr/presentation/qr_page.dart';
import '../../features/wallet/presentation/topup_page.dart';
import '../../features/wallet/presentation/transactions_page.dart';
import '../../features/wallet/presentation/wallet_page.dart';

/// Routes that work without an account: the event catalogue and the event
/// experience (program, news, info) are public.
const publicRoutes = {
  '/login',
  '/register',
  '/forgot-password',
  '/reset-password',
  '/events',
  '/program',
  '/news',
  '/info',
};

bool isPublicLocation(String path) =>
    publicRoutes.contains(path) ||
    ['/events/', '/artists/', '/news/', '/info/'].any(path.startsWith);

/// Shell tabs; the wallet (index 2) and profile (index 4) need an account.
const shellTabs = ['/program', '/news', '/', '/info', '/profile'];

/// Redirect logic, separate for testing.
String? authRedirect({
  required bool loading,
  required bool signedIn,
  required String path,
}) {
  if (loading) return path == '/splash' ? null : '/splash';
  // Signed out at start-up: open on the (public) program, not on the login.
  if (!signedIn && path == '/splash') return '/program';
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
      // An app locked to one event has no catalogue: it shows that event.
      final config = ref.read(appConfigProvider);
      if (config.isEventLocked && state.uri.path == '/events') {
        return '/events/${config.lockedEventId}';
      }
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
            routes: [
              GoRoute(path: '/program', builder: (_, _) => const ProgramPage()),
            ],
          ),
          StatefulShellBranch(
            routes: [
              GoRoute(path: '/news', builder: (_, _) => const NewsPage()),
            ],
          ),
          StatefulShellBranch(
            routes: [GoRoute(path: '/', builder: (_, _) => const WalletPage())],
          ),
          StatefulShellBranch(
            routes: [
              GoRoute(path: '/info', builder: (_, _) => const InfoHubPage()),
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
      GoRoute(
        path: '/artists/:id',
        builder: (_, state) =>
            ArtistPage(artistId: state.pathParameters['id']!),
      ),
      GoRoute(
        path: '/news/:id',
        builder: (_, state) =>
            NewsDetailPage(newsId: state.pathParameters['id']!),
      ),
      GoRoute(
        path: '/info/:id',
        builder: (_, state) =>
            InfoDetailPage(pageId: state.pathParameters['id']!),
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
    final l10n = AppLocalizations.of(context);
    final signedIn = ref.watch(authControllerProvider).value != null;
    return Scaffold(
      body: shell,
      bottomNavigationBar: NavigationBar(
        selectedIndex: shell.currentIndex,
        onDestinationSelected: (i) {
          if (!signedIn && !isPublicLocation(shellTabs[i])) {
            context.push('/login');
            return;
          }
          shell.goBranch(i, initialLocation: i == shell.currentIndex);
        },
        destinations: [
          NavigationDestination(
            icon: const Icon(Icons.calendar_month_outlined),
            selectedIcon: const Icon(Icons.calendar_month),
            label: l10n.tabProgram,
          ),
          NavigationDestination(
            icon: const Icon(Icons.campaign_outlined),
            selectedIcon: const Icon(Icons.campaign),
            label: l10n.tabNews,
          ),
          NavigationDestination(
            icon: const Icon(Icons.account_balance_wallet_outlined),
            selectedIcon: const Icon(Icons.account_balance_wallet),
            label: l10n.tabWallet,
          ),
          NavigationDestination(
            icon: const Icon(Icons.info_outline),
            selectedIcon: const Icon(Icons.info),
            label: l10n.tabInfo,
          ),
          NavigationDestination(
            icon: const Icon(Icons.person_outline),
            selectedIcon: const Icon(Icons.person),
            label: l10n.tabProfile,
          ),
        ],
      ),
    );
  }
}
