import 'package:flutter_riverpod/flutter_riverpod.dart';

enum SyncState { idle, syncing, synced, offline, error }

class SyncStatus {
  const SyncStatus({
    this.state = SyncState.idle,
    this.lastSyncedAt,
    this.message,
  });

  final SyncState state;
  final DateTime? lastSyncedAt;
  final String? message;

  bool get isOffline => state == SyncState.offline;
}

/// App-wide synchronisation status, shown in the banner on every screen.
class SyncStatusNotifier extends Notifier<SyncStatus> {
  @override
  SyncStatus build() => const SyncStatus();

  void syncing() => state = SyncStatus(
    state: SyncState.syncing,
    lastSyncedAt: state.lastSyncedAt,
  );

  void synced([DateTime? at]) => state = SyncStatus(
    state: SyncState.synced,
    lastSyncedAt: at ?? DateTime.now(),
  );

  void offline() => state = SyncStatus(
    state: SyncState.offline,
    lastSyncedAt: state.lastSyncedAt,
  );

  void error(String message) => state = SyncStatus(
    state: SyncState.error,
    lastSyncedAt: state.lastSyncedAt,
    message: message,
  );
}

final syncStatusProvider = NotifierProvider<SyncStatusNotifier, SyncStatus>(
  SyncStatusNotifier.new,
);
