import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:material_ui/material_ui.dart';

import '../../core/format/money.dart';
import '../../core/sync/sync_status.dart';

/// Shows whether the screen shows live or locally stored data.
class SyncStatusBanner extends ConsumerWidget {
  const SyncStatusBanner({super.key});

  @override
  Widget build(BuildContext context, WidgetRef ref) {
    final status = ref.watch(syncStatusProvider);
    final scheme = Theme.of(context).colorScheme;
    final last = status.lastSyncedAt != null
        ? ' Laatst bijgewerkt: ${formatDateTime(status.lastSyncedAt!)}.'
        : '';

    final (IconData icon, String text, Color bg, Color fg)? config =
        switch (status.state) {
          SyncState.offline => (
            Icons.cloud_off,
            'Offline: je ziet de laatst bewaarde gegevens.$last',
            scheme.tertiaryContainer,
            scheme.onTertiaryContainer,
          ),
          SyncState.error => (
            Icons.sync_problem,
            'Synchroniseren mislukt.$last',
            scheme.errorContainer,
            scheme.onErrorContainer,
          ),
          SyncState.syncing => (
            Icons.sync,
            'Bezig met synchroniseren…',
            scheme.surfaceContainerHighest,
            scheme.onSurfaceVariant,
          ),
          _ => null,
        };
    if (config == null) return const SizedBox.shrink();

    return Semantics(
      liveRegion: true,
      child: Material(
        color: config.$3,
        child: Padding(
          padding: const EdgeInsets.symmetric(horizontal: 16, vertical: 8),
          child: Row(
            children: [
              Icon(config.$1, size: 18, color: config.$4),
              const SizedBox(width: 8),
              Expanded(
                child: Text(config.$2, style: TextStyle(color: config.$4)),
              ),
            ],
          ),
        ),
      ),
    );
  }
}
