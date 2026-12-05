import 'dart:async';

import 'package:dio/dio.dart';
import 'package:eventos_visitor/core/providers.dart';
import 'package:eventos_visitor/core/storage/local_database.dart';
import 'package:eventos_visitor/core/storage/secure_store.dart';
import 'package:eventos_visitor/features/experience/application/experience_providers.dart';
import 'package:eventos_visitor/features/experience/data/content_repository.dart';
import 'package:eventos_visitor/features/experience/presentation/info_page.dart';
import 'package:eventos_visitor/features/experience/presentation/program_page.dart';
import 'package:eventos_visitor/features/experience/push/push_service.dart';
import 'package:eventos_visitor/l10n/delegates.dart';
import 'package:eventos_visitor/l10n/generated/app_localizations.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:intl/date_symbol_data_local.dart';
import 'package:material_ui/material_ui.dart';

import '../../helpers/content_fixture.dart';
import '../../helpers/fake_api.dart';
import '../../helpers/test_db.dart';

class FakePush implements PushService {
  @override
  bool get available => true;
  @override
  String get platform => 'android';
  @override
  Future<String?> token() async => 'fcm-test-token-0123456789';
  @override
  Stream<String> get tokenRefresh => const Stream.empty();
  @override
  Stream<PushMessageEvent> get messages => const Stream.empty();
}

void main() {
  late FakeApi api;
  late Dio dio;
  late LocalDatabase db;
  const contentPath = '/public/events/$eventId/content';
  // Friday 9 July 2027, 21:30 in Brussels: De Nachtegalen are playing.
  final now = DateTime.utc(2027, 7, 9, 19, 30);

  setUpAll(() => initializeDateFormatting());

  setUp(() async {
    api = FakeApi();
    dio = Dio(BaseOptions(baseUrl: 'https://api.test/api/v1'))
      ..httpClientAdapter = api;
    db = await openTestDatabase();
    api.reply('GET', contentPath, 200, {'data': contentJson()});
    api.reply('POST', '/public/push-devices', 201, {
      'data': {'id': 'dev-1', 'secret': 'sec'},
    });
    api.reply('PUT', '/public/push-devices/dev-1/subscriptions/$eventId', 200, {
      'data': {},
    });
  });

  tearDown(() => db.close());

  Future<void> pump(
    WidgetTester tester,
    Widget page, {
    Locale locale = const Locale('nl'),
    double textScale = 1,
  }) async {
    final container = ProviderContainer(
      overrides: [
        localDatabaseProvider.overrideWithValue(db),
        dioProvider.overrideWithValue(dio),
        secureStoreProvider.overrideWithValue(MemorySecureStore()),
        experienceEventIdProvider.overrideWithValue(eventId),
        pushServiceProvider.overrideWithValue(FakePush()),
      ],
    );
    addTearDown(container.dispose);
    await tester.runAsync(() async {
      // Load stored data in the real zone (sqflite does not run in fake time).
      container.listen(favoritesProvider, (_, _) {});
      container.listen(contentProvider, (_, _) {});
      await container.read(favoritesProvider.future);
      await container.read(contentProvider.future);
      await Future<void>.delayed(const Duration(milliseconds: 100));
      await tester.pumpWidget(
        UncontrolledProviderScope(
          container: container,
          child: MaterialApp(
            locale: locale,
            supportedLocales: AppLocalizations.supportedLocales,
            localizationsDelegates: appLocalizationsDelegates,
            builder: (context, child) => MediaQuery(
              data: MediaQuery.of(context)
                  .copyWith(textScaler: TextScaler.linear(textScale)),
              child: child!,
            ),
            home: page,
          ),
        ),
      );
      await Future<void>.delayed(const Duration(milliseconds: 300));
    });
    await tester.pumpAndSettle();
  }

  /// Taps in the real zone so the database work the tap starts can finish.
  Future<void> tapAndSettle(WidgetTester tester, Finder finder) async {
    await tester.runAsync(() async {
      await tester.tap(finder);
      await Future<void>.delayed(const Duration(milliseconds: 300));
    });
    await tester.pumpAndSettle();
  }

  Future<void> settle(WidgetTester tester) async {
    await tester.runAsync(
      () => Future<void>.delayed(const Duration(milliseconds: 300)),
    );
    await tester.pumpAndSettle();
  }

  testWidgets(
    'the program shows the festival days, late shows on the right day and status',
    (tester) async {
      await pump(tester, ProgramPage(now: () => now));

      expect(find.text('Zomerklanken Festival 2027'), findsOneWidget);
      expect(find.text('Vr 9'), findsOneWidget);
      expect(find.text('Za 10'), findsOneWidget);
      expect(find.text('De Nachtegalen'), findsOneWidget);
      expect(
        find.text('Lumen Collective'),
        findsOneWidget,
        reason: 'the 01:00 show belongs to Friday',
      );
      expect(find.text('01:00'), findsOneWidget);
      expect(find.text('Nu bezig'), findsOneWidget);

      await tester.tap(find.text('Za 10'));
      await tester.pumpAndSettle();
      expect(find.text('Geannuleerd'), findsOneWidget);
      await tester.pumpWidget(const SizedBox());
    },
  );

  testWidgets(
    'a favorite is stored on the device, filters the program and is sent for push',
    (tester) async {
      await pump(tester, ProgramPage(now: () => now));

      await tapAndSettle(
        tester,
        find.byTooltip('De Nachtegalen 21:00 toevoegen aan favorieten'),
      );
      expect(
        find.byTooltip('De Nachtegalen 21:00 verwijderen uit favorieten'),
        findsOneWidget,
      );
      expect(
        await tester.runAsync(() => FavoritesRepository(db).all(eventId)),
        {p1},
      );

      await tester.tap(find.text('Mijn favorieten'));
      await tester.pumpAndSettle();
      expect(find.text('De Nachtegalen'), findsOneWidget);
      expect(find.text('Lumen Collective'), findsNothing);

      final put = api.called('PUT', '/subscriptions/$eventId').last;
      expect(put.data['favorites'], [p1]);
      expect(put.headers['X-Device-Secret'], 'sec');
      expect(
        await tester.runAsync(
          () => db.getState(FavoritesRepository.dirtyKey(eventId)),
        ),
        isNull,
        reason: 'synced',
      );
      await tester.pumpWidget(const SizedBox());
    },
  );

  testWidgets(
    'favorites changed offline are sent once the connection is back',
    (tester) async {
      api.offline = true;
      // Offline with a stored copy.
      await tester.runAsync(
        () => ContentRepository(
          dio: Dio(BaseOptions(baseUrl: 'https://api.test/api/v1'))
            ..httpClientAdapter = (FakeApi()
              ..reply('GET', contentPath, 200, {'data': contentJson()})),
          db: db,
        ).sync(eventId),
      );
      await pump(tester, ProgramPage(now: () => now));
      expect(find.textContaining('Offline'), findsOneWidget);

      await tapAndSettle(
        tester,
        find.byTooltip('De Nachtegalen 21:00 toevoegen aan favorieten'),
      );
      expect(
        await tester.runAsync(
          () => db.getState(FavoritesRepository.dirtyKey(eventId)),
        ),
        '1',
      );

      api.offline = false;
      final container = ProviderScope.containerOf(
        tester.element(find.byType(ProgramPage)),
      );
      await tester.runAsync(() async {
        await container.read(contentProvider.notifier).refresh();
        await Future<void>.delayed(const Duration(milliseconds: 300));
      });
      await settle(tester);
      expect(find.textContaining('Offline'), findsNothing);
      expect(
        api.called('PUT', '/subscriptions/$eventId').last.data['favorites'],
        [p1],
      );
      expect(
        await tester.runAsync(
          () => db.getState(FavoritesRepository.dirtyKey(eventId)),
        ),
        isNull,
      );
      await tester.pumpWidget(const SizedBox());
    },
  );

  testWidgets(
    'the app speaks the visitor\'s language and translates the content',
    (tester) async {
      await pump(
        tester,
        ProgramPage(now: () => now),
        locale: const Locale('en'),
      );
      expect(find.text('My favourites'), findsOneWidget);
      expect(find.text('Main stage'), findsWidgets);
      expect(find.text('Now playing'), findsOneWidget);
      expect(
        find.byTooltip('Add De Nachtegalen 21:00 to favourites'),
        findsOneWidget,
      );
      await tester.pumpWidget(const SizedBox());
    },
  );

  testWidgets(
    'info: emergency number, practical info, FAQ and contact, also in French',
    (tester) async {
      await pump(tester, const InfoHubPage(), locale: const Locale('fr'));
      expect(find.text('Numéro d’urgence'), findsOneWidget);
      expect(
        find.text('Bereikbaarheid'),
        findsOneWidget,
        reason: 'no French text: default language',
      );
      await tester.tap(find.text('Mag ik eten meenemen?'));
      await tester.pumpAndSettle();
      expect(find.text('Nee.'), findsOneWidget);
      await tester.scrollUntilVisible(
        find.text('info@zomerklanken.example'),
        200,
        scrollable: find.byType(Scrollable).first,
      );
      expect(find.text('info@zomerklanken.example'), findsOneWidget);
      await tester.pumpWidget(const SizedBox());
    },
  );

  testWidgets('program and info meet the accessibility guidelines', (
    tester,
  ) async {
    final handle = tester.ensureSemantics();
    for (final page in [ProgramPage(now: () => now), const InfoHubPage()]) {
      await pump(tester, page);
      await expectLater(tester, meetsGuideline(androidTapTargetGuideline));
      await expectLater(tester, meetsGuideline(iOSTapTargetGuideline));
      await expectLater(tester, meetsGuideline(labeledTapTargetGuideline));
      await expectLater(tester, meetsGuideline(textContrastGuideline));
      await tester.pumpWidget(const SizedBox());
    }
    handle.dispose();
  });

  testWidgets('large text (200%) does not break the program', (tester) async {
    await pump(tester, ProgramPage(now: () => now), textScale: 2);
    expect(tester.takeException(), isNull);
    expect(find.text('De Nachtegalen'), findsOneWidget);
    await tester.pumpWidget(const SizedBox());
  });

  testWidgets('without a chosen event the visitor is asked to choose one', (
    tester,
  ) async {
    await tester.runAsync(() async {
      await tester.pumpWidget(
        ProviderScope(
          overrides: [
            localDatabaseProvider.overrideWithValue(db),
            dioProvider.overrideWithValue(dio),
            experienceEventIdProvider.overrideWithValue(null),
          ],
          child: MaterialApp(
            locale: const Locale('nl'),
            supportedLocales: AppLocalizations.supportedLocales,
            localizationsDelegates: appLocalizationsDelegates,
            home: const ProgramPage(),
          ),
        ),
      );
      await Future<void>.delayed(const Duration(milliseconds: 100));
    });
    await tester.pumpAndSettle();
    expect(find.text('Kies een evenement'), findsOneWidget);
    expect(find.text('Evenement kiezen'), findsOneWidget);
    await tester.pumpWidget(const SizedBox());
  });
}
