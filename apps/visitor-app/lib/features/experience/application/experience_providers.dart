import 'dart:async';
import 'dart:ui' show PlatformDispatcher;

import 'package:flutter_riverpod/flutter_riverpod.dart';

import '../../../core/api/api_exception.dart';
import '../../../core/providers.dart';
import '../../../core/sync/sync_status.dart';
import '../../../core/theme/brand_theme.dart';
import '../../events/application/events_providers.dart';
import '../data/content_repository.dart';
import '../data/push_repository.dart';
import '../domain/content.dart';
import '../push/push_service.dart';

final contentRepositoryProvider = Provider<ContentRepository>(
  (ref) => ContentRepository(
    dio: ref.watch(dioProvider),
    db: ref.watch(localDatabaseProvider),
  ),
);

final favoritesRepositoryProvider = Provider<FavoritesRepository>(
  (ref) => FavoritesRepository(ref.watch(localDatabaseProvider)),
);

/// Overridden in main() with the Firebase service when it is configured.
final pushServiceProvider = Provider<PushService>(
  (ref) => const NoPushService(),
);

final pushRepositoryProvider = Provider<PushRepository>(
  (ref) => PushRepository(
    dio: ref.watch(dioProvider),
    store: ref.watch(secureStoreProvider),
  ),
);

/// The event whose program, news and info the app shows: the selected event.
final experienceEventIdProvider = Provider<String?>(
  (ref) => ref.watch(selectedEventProvider).value?.id,
);

/// Device language, limited to the languages the app supports.
String deviceLanguage() {
  final code = PlatformDispatcher.instance.locale.languageCode;
  return supportedContentLocales.contains(code) ? code : 'nl';
}

/// Content of the selected event: the offline copy at once, then a sync with the server.
class ContentController extends AsyncNotifier<ContentResult?> {
  bool _syncing = false;

  @override
  Future<ContentResult?> build() async {
    final eventId = ref.watch(experienceEventIdProvider);
    if (eventId == null) return null;
    final cached = await ref.read(contentRepositoryProvider).cached(eventId);
    if (cached == null) return _sync(eventId, rethrowErrors: true);
    Future.microtask(refresh);
    return cached;
  }

  /// Syncs with the server (pull-to-refresh, app resume, connection back, push).
  Future<void> refresh() async {
    final eventId = ref.read(experienceEventIdProvider);
    if (eventId == null || _syncing) return;
    final result = await _sync(eventId);
    if (result != null && ref.mounted) state = AsyncData(result);
  }

  Future<ContentResult?> _sync(
    String eventId, {
    bool rethrowErrors = false,
  }) async {
    _syncing = true;
    final status = ref.read(syncStatusProvider.notifier);
    try {
      final result = await ref.read(contentRepositoryProvider).sync(eventId);
      result.fromCache ? status.offline() : status.synced(result.syncedAt);
      if (result.changed) {
        await ref
            .read(favoritesRepositoryProvider)
            .prune(
              eventId,
              result.content.performances.map((p) => p.id).toSet(),
            );
        if (ref.mounted) ref.invalidate(favoritesProvider);
      }
      if (!result.fromCache) {
        unawaited(ref.read(pushSyncProvider).flush(eventId));
      }
      return result;
    } on ApiException {
      if (rethrowErrors) rethrow;
      return null;
    } finally {
      _syncing = false;
    }
  }
}

final contentProvider =
    AsyncNotifierProvider<ContentController, ContentResult?>(
      ContentController.new,
    );

/// Favorite performances of the selected event (stored on the device).
class FavoritesController extends AsyncNotifier<Set<String>> {
  @override
  Future<Set<String>> build() async {
    final eventId = ref.watch(experienceEventIdProvider);
    if (eventId == null) return {};
    return ref.read(favoritesRepositoryProvider).all(eventId);
  }

  Future<void> toggle(String performanceId) async {
    final eventId = ref.read(experienceEventIdProvider);
    if (eventId == null) return;
    // Wait for the stored favorites: a tap during loading would otherwise be
    // overwritten when the load finishes.
    final current = await future;
    final favorite = !current.contains(performanceId);
    state = AsyncData(
      favorite
          ? {...current, performanceId}
          : ({...current}..remove(performanceId)),
    );
    await ref
        .read(favoritesRepositoryProvider)
        .set(eventId, performanceId, favorite);
    unawaited(ref.read(pushSyncProvider).flush(eventId));
  }
}

final favoritesProvider =
    AsyncNotifierProvider<FavoritesController, Set<String>>(
      FavoritesController.new,
    );

/// Notification choices for the selected event.
class NotificationPrefsController extends AsyncNotifier<NotificationPrefs> {
  static String key(String eventId, String kind) => 'notify_$kind:$eventId';

  @override
  Future<NotificationPrefs> build() async {
    final eventId = ref.watch(experienceEventIdProvider);
    if (eventId == null) return const NotificationPrefs();
    final db = ref.read(localDatabaseProvider);
    return NotificationPrefs(
      news: await db.getState(key(eventId, 'news')) != '0',
      programChanges: await db.getState(key(eventId, 'program')) != '0',
    );
  }

  Future<void> set({bool? news, bool? programChanges}) async {
    final eventId = ref.read(experienceEventIdProvider);
    if (eventId == null) return;
    final next = (state.value ?? const NotificationPrefs()).copyWith(
      news: news,
      programChanges: programChanges,
    );
    state = AsyncData(next);
    final db = ref.read(localDatabaseProvider);
    await db.setState(key(eventId, 'news'), next.news ? '1' : '0');
    await db.setState(key(eventId, 'program'), next.programChanges ? '1' : '0');
    await db.setState(FavoritesRepository.dirtyKey(eventId), '1');
    unawaited(ref.read(pushSyncProvider).flush(eventId));
  }
}

final notificationPrefsProvider =
    AsyncNotifierProvider<NotificationPrefsController, NotificationPrefs>(
      NotificationPrefsController.new,
    );

/// Sends favorites and notification choices to the server when they changed and a
/// connection is available; retried on the next sync otherwise.
class PushSync {
  PushSync(this.ref);

  final Ref ref;
  bool _running = false;

  Future<bool> flush(String eventId, {bool force = false}) async {
    final service = ref.read(pushServiceProvider);
    if (!service.available || _running) return false;
    final db = ref.read(localDatabaseProvider);
    if (!force &&
        await db.getState(FavoritesRepository.dirtyKey(eventId)) == null &&
        await db.getState('push_synced:$eventId') != null) {
      return false;
    }
    _running = true;
    try {
      final token = await service.token();
      if (token == null) return false;
      await ref
          .read(pushRepositoryProvider)
          .syncEvent(
            eventId: eventId,
            token: token,
            platform: service.platform,
            locale: deviceLanguage(),
            appVersion: ref.read(appConfigProvider).appVersion,
            prefs: NotificationPrefs(
              news:
                  await db.getState(
                    NotificationPrefsController.key(eventId, 'news'),
                  ) !=
                  '0',
              programChanges:
                  await db.getState(
                    NotificationPrefsController.key(eventId, 'program'),
                  ) !=
                  '0',
            ),
            favorites: await ref.read(favoritesRepositoryProvider).all(eventId),
          );
      await db.setState(FavoritesRepository.dirtyKey(eventId), null);
      await db.setState(
        'push_synced:$eventId',
        DateTime.now().toUtc().toIso8601String(),
      );
      return true;
    } catch (_) {
      return false; // stays dirty: retried on the next sync
    } finally {
      _running = false;
    }
  }
}

final pushSyncProvider = Provider<PushSync>((ref) => PushSync(ref));

/// App branding: the selected event's content branding (event override), else the
/// event catalogue branding, else EventOS.
final appBrandProvider = Provider<Brand>(
  (ref) =>
      ref.watch(contentProvider).value?.content.brand ??
      ref.watch(brandProvider),
);
