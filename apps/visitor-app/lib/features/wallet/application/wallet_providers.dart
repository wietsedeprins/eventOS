import 'package:flutter_riverpod/flutter_riverpod.dart';

import '../../../core/api/api_exception.dart';
import '../../../core/providers.dart';
import '../../../core/sync/sync_status.dart';
import '../../events/application/events_providers.dart';
import '../../events/domain/event.dart';
import '../data/wallet_repository.dart';
import '../domain/wallet.dart';

const _pinnedKeys = String.fromEnvironment('SNAPSHOT_PUBLIC_KEYS');

final walletRepositoryProvider = Provider<WalletRepository>(
  (ref) => WalletRepository(
    dio: ref.watch(dioProvider),
    db: ref.watch(localDatabaseProvider),
    pinnedKeys: parsePinnedKeys(_pinnedKeys),
  ),
);

/// Wallet of the selected event (null if the visitor has not selected one yet).
final currentWalletProvider = FutureProvider.autoDispose<WalletView?>((
  ref,
) async {
  final event = await ref.watch(selectedEventProvider.future);
  if (event == null) return null;
  final sync = ref.read(syncStatusProvider.notifier)..syncing();
  try {
    final view = await ref.watch(walletRepositoryProvider).forEvent(event.id);
    view?.fromCache == true ? sync.offline() : sync.synced();
    return view;
  } on ApiException catch (e) {
    sync.error(e.message);
    rethrow;
  }
});

final walletTransactionsProvider = FutureProvider.autoDispose
    .family<
      ({List<WalletTransaction> items, bool fromCache, String? nextBefore}),
      String
    >(
      (ref, walletId) =>
          ref.watch(walletRepositoryProvider).transactions(walletId),
    );

/// Selecting an event opens the wallet for it on the server and makes it the
/// app's active event (branding, home screen).
Future<void> selectEvent(WidgetRef ref, EventInfo event) async {
  final view = await ref.read(walletRepositoryProvider).openForEvent(event.id);
  await ref.read(selectedEventProvider.notifier).select(view.wallet.event);
  ref.invalidate(currentWalletProvider);
}
