import 'package:flutter_riverpod/flutter_riverpod.dart';

import '../../../core/providers.dart';
import '../../../core/sync/sync_status.dart';
import '../../../core/theme/brand_theme.dart';
import '../../branded/branded_app.dart';
import '../data/events_repository.dart';
import '../domain/event.dart';

final eventsRepositoryProvider = Provider<EventsRepository>(
  (ref) => EventsRepository(
    dio: ref.watch(dioProvider),
    db: ref.watch(localDatabaseProvider),
    organizationId: ref.watch(appConfigProvider).lockedOrganizationId,
  ),
);

final eventSearchProvider = NotifierProvider<EventSearch, String>(
  EventSearch.new,
);

class EventSearch extends Notifier<String> {
  @override
  String build() => '';

  void set(String value) => state = value;
}

final eventListProvider = FutureProvider.autoDispose<Cached<List<EventInfo>>>((
  ref,
) async {
  final query = ref.watch(eventSearchProvider);
  final result = await ref.watch(eventsRepositoryProvider).list(query: query);
  _reportSync(ref, result.fromCache);
  return result;
});

final eventDetailProvider = FutureProvider.autoDispose
    .family<Cached<EventInfo>, String>((ref, id) async {
      final result = await ref.watch(eventsRepositoryProvider).get(id);
      _reportSync(ref, result.fromCache);
      return result;
    });

void _reportSync(Ref ref, bool fromCache) {
  final sync = ref.read(syncStatusProvider.notifier);
  fromCache ? sync.offline() : sync.synced();
}

/// The event the visitor is "at": drives the app branding and the home screen.
/// Persisted locally so the app opens on it, also offline.
class SelectedEventController extends AsyncNotifier<EventInfo?> {
  @override
  Future<EventInfo?> build() async {
    final repo = ref.watch(eventsRepositoryProvider);
    final config = ref.watch(appConfigProvider);
    // An app locked to one event always opens on it (cached first, for offline use).
    if (config.isEventLocked) {
      final cached = await repo.cachedEvent(config.lockedEventId);
      if (cached != null) return cached;
      try {
        final fetched = await repo.get(config.lockedEventId);
        await repo.setSelectedEventId(fetched.value.id);
        return fetched.value;
      } catch (_) {
        return null;
      }
    }
    final id = await repo.selectedEventId();
    return id == null ? null : repo.cachedEvent(id);
  }

  Future<void> select(EventInfo event) async {
    final repo = ref.read(eventsRepositoryProvider);
    await repo.cacheAll([event]);
    await repo.setSelectedEventId(event.id);
    state = AsyncData(event);
  }

  Future<void> clear() async {
    await ref.read(eventsRepositoryProvider).setSelectedEventId(null);
    state = const AsyncData(null);
  }
}

final selectedEventProvider =
    AsyncNotifierProvider<SelectedEventController, EventInfo?>(
      SelectedEventController.new,
    );

final brandProvider = Provider<Brand>(
  (ref) =>
      ref.watch(selectedEventProvider).value?.brand ??
      ref.watch(appDefaultBrandProvider),
);
