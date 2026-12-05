import 'package:dio/dio.dart';
import 'package:eventos_visitor/core/api/api_exception.dart';
import 'package:eventos_visitor/core/storage/local_database.dart';
import 'package:eventos_visitor/core/storage/secure_store.dart';
import 'package:eventos_visitor/features/experience/data/content_repository.dart';
import 'package:eventos_visitor/features/experience/data/push_repository.dart';
import 'package:eventos_visitor/features/experience/domain/content.dart';
import 'package:flutter_test/flutter_test.dart';

import '../../helpers/content_fixture.dart';
import '../../helpers/fake_api.dart';
import '../../helpers/test_db.dart';

void main() {
  late FakeApi api;
  late Dio dio;
  late LocalDatabase db;
  const path = '/public/events/$eventId/content';

  setUp(() async {
    api = FakeApi();
    dio = Dio(BaseOptions(baseUrl: 'https://api.test/api/v1'))
      ..httpClientAdapter = api;
    db = await openTestDatabase();
  });

  tearDown(() => db.close());

  group('content bundle', () {
    test('is stored for offline use and revalidated with its ETag', () async {
      final repo = ContentRepository(dio: dio, db: db);
      api.reply('GET', path, 200, {'data': contentJson()});

      final first = await repo.sync(eventId);
      expect(first.changed, isTrue);
      expect(first.fromCache, isFalse);
      expect(first.content.performances, hasLength(3));
      expect(api.requests.single.headers['If-None-Match'], isNull);

      // Unchanged: the server answers 304, the stored copy is used.
      api.reply('GET', path, 304);
      final second = await repo.sync(eventId);
      expect(api.requests.last.headers['If-None-Match'], '"etag-3"');
      expect(second.changed, isFalse);
      expect(second.fromCache, isFalse);
      expect(second.content.version, 3);

      // Offline: the last copy, marked as such.
      api.offline = true;
      final offline = await repo.sync(eventId);
      expect(offline.fromCache, isTrue);
      expect(
        offline.content.faq.single.question.of('en', 'nl'),
        'Can I bring food?',
      );
      expect(offline.syncedAt, isNotNull);
    });

    test('new content replaces the copy; an event that is no longer public is removed', () async {
      final repo = ContentRepository(dio: dio, db: db);
      api.reply('GET', path, 200, {'data': contentJson()});
      await repo.sync(eventId);

      api.reply('GET', path, 200, {
        'data': contentJson(version: 4, etag: 'etag-4', news: []),
      });
      final updated = await repo.sync(eventId);
      expect(updated.content.version, 4);
      expect(updated.content.news, isEmpty);
      expect((await repo.cached(eventId))!.content.version, 4);

      api.reply('GET', path, 404, {'title': 'Niet gevonden.', 'status': 404});
      await expectLater(repo.sync(eventId), throwsA(isA<ApiException>()));
      expect(await repo.cached(eventId), isNull);
    });

    test('without a copy, being offline is an error', () async {
      api.offline = true;
      await expectLater(
        ContentRepository(dio: dio, db: db).sync(eventId),
        throwsA(isA<ApiException>()),
      );
    });
  });

  group('content model', () {
    final content = EventContent.fromJson(contentJson());

    test('texts fall back to the default language, then any language', () {
      expect(content.t(content.stages.first.name, 'en'), 'Main stage');
      expect(content.t(content.stages.first.name, 'fr'), 'Hoofdpodium');
      expect(const Tr({'en': 'Only English'}).of('fr', 'nl'), 'Only English');
      expect(const Tr({'nl': ' ', 'en': 'X'}).of('nl', 'nl'), 'X');
    });

    test('late-night shows belong to the festival day they started on', () {
      expect(content.days, ['2027-07-09', '2027-07-10']);
      final night = content.performances.firstWhere((p) => p.id == p2);
      expect(night.day, '2027-07-09');
      expect(night.startTime, '01:00');
      expect(night.isPlayingAt(DateTime.utc(2027, 7, 9, 23, 30)), isTrue);
      expect(
        content.performances
            .firstWhere((p) => p.id == p3)
            .isPlayingAt(DateTime.utc(2027, 7, 10, 18, 30)),
        isFalse,
        reason: 'cancelled',
      );
    });
  });

  group('favorites', () {
    test('are kept on the device, marked for sync and pruned when performances disappear', () async {
      final repo = FavoritesRepository(db);
      await repo.set(eventId, p1, true);
      await repo.set(eventId, p2, true);
      await repo.set(eventId, p2, false);
      expect(await repo.all(eventId), {p1});
      expect(await db.getState(FavoritesRepository.dirtyKey(eventId)), '1');

      await repo.prune(eventId, {p2, p3});
      expect(await repo.all(eventId), isEmpty);
    });

    test('survive logout (they are not personal data)', () async {
      final repo = FavoritesRepository(db);
      await repo.set(eventId, p1, true);
      await db.clearPersonalData();
      expect(await repo.all(eventId), {p1});
    });
  });

  group('push registration', () {
    test(
      'registers once, then only sends the subscription with the device secret',
      () async {
        final store = MemorySecureStore();
        final repo = PushRepository(dio: dio, store: store);
        api.reply('POST', '/public/push-devices', 201, {
          'data': {'id': 'dev-1', 'secret': 's3cret'},
        });
        api.reply(
          'PUT',
          '/public/push-devices/dev-1/subscriptions/$eventId',
          200,
          {'data': {}},
        );
        api.reply('PATCH', '/public/push-devices/dev-1', 200, {'data': {}});

        Future<void> sync({
          String locale = 'nl',
          Set<String> favorites = const {p1},
        }) => repo.syncEvent(
          eventId: eventId,
          token: 'fcm-token-1',
          platform: 'android',
          locale: locale,
          appVersion: '1.0.0',
          prefs: const NotificationPrefs(news: false),
          favorites: favorites,
        );

        await sync();
        await sync(favorites: {p1, p2});
        expect(api.called('POST', '/public/push-devices'), hasLength(1));
        final puts = api.called('PUT', '/subscriptions/$eventId');
        expect(puts, hasLength(2));
        expect(puts.last.headers['X-Device-Secret'], 's3cret');
        expect(puts.last.data, {
          'news': false,
          'program_changes': true,
          'favorites': [p1, p2],
        });
        expect(api.called('PATCH', '/public/push-devices/dev-1'), isEmpty);

        // A new language is sent to the server (notifications in the right language).
        await sync(locale: 'fr');
        expect(
          api
              .called('PATCH', '/public/push-devices/dev-1')
              .single
              .data['locale'],
          'fr',
        );
      },
    );

    test(
      'registers again when the server no longer knows the device',
      () async {
        final store = MemorySecureStore()
          ..values.addAll({
            PushRepository.idKey: 'old',
            PushRepository.secretKey: 'x',
            PushRepository.tokenKey: 'other',
            PushRepository.localeKey: 'nl',
          });
        final repo = PushRepository(dio: dio, store: store);
        api.reply('PATCH', '/public/push-devices/old', 404, {
          'title': 'Niet gevonden.',
          'status': 404,
        });
        api.reply('POST', '/public/push-devices', 201, {
          'data': {'id': 'new', 'secret': 'y'},
        });
        api.reply(
          'PUT',
          '/public/push-devices/new/subscriptions/$eventId',
          200,
          {'data': {}},
        );

        await repo.syncEvent(
          eventId: eventId,
          token: 'fcm-token-2',
          platform: 'ios',
          locale: 'nl',
          appVersion: '1',
          prefs: const NotificationPrefs(),
          favorites: const {},
        );
        expect(await store.read(PushRepository.idKey), 'new');
        expect(
          api.called('PUT', '/public/push-devices/new/subscriptions/$eventId'),
          hasLength(1),
        );
      },
    );
  });
}
