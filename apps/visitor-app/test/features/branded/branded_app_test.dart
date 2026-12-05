import 'package:dio/dio.dart';
import 'package:eventos_visitor/core/config/app_config.dart';
import 'package:eventos_visitor/core/theme/brand_theme.dart';
import 'package:eventos_visitor/features/branded/branded_app.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:material_ui/material_ui.dart';

import '../../helpers/fake_api.dart';
import '../../helpers/test_db.dart';

Map<String, dynamic> runtime({bool available = true, String? event}) => {
  'key': 'zomerfest',
  'app_name': 'Zomerfest',
  'status': available ? 'live' : 'suspended',
  'available': available,
  'message': available ? null : 'Deze app is tijdelijk niet beschikbaar.',
  'lock': {
    'organization': {'id': 'org-uuid', 'name': 'Zomerfest vzw'},
    'event': event == null ? null : {'id': event, 'name': 'Zomerfest 2027'},
  },
  'splash_color': '#112233',
  'branding': {
    'primary_color': '#112233',
    'accent_color': '#445566',
    'display_name': 'Zomerfest',
  },
};

void main() {
  test('the central app is not branded and has no lock', () {
    const config = AppConfig(apiBaseUrl: 'http://x');
    expect(config.isBranded, isFalse);
    expect(config.isOrganizationLocked, isFalse);
    expect(config.isEventLocked, isFalse);
    expect(config.fonts, isEmpty);
  });

  test('a branded build reads its lock, name, colours and fonts', () {
    const config = AppConfig(
      apiBaseUrl: 'http://x',
      brandKey: 'zomerfest',
      lockedOrganizationId: 'org-uuid',
      lockedEventId: 'event-uuid',
      appName: 'Zomerfest',
      brandPrimary: '#112233',
      brandAccent: 'not-a-colour',
      bundledFonts: 'montserrat, inter,',
    );
    expect(config.isBranded, isTrue);
    expect(config.isEventLocked, isTrue);
    expect(config.fonts, {'montserrat', 'inter'});

    final build = BrandedAppConfig.fromBuild(config);
    expect(build.appName, 'Zomerfest');
    expect(build.brand.primary, const Color(0xFF112233));
    expect(build.brand.accent, Brand.eventos.accent);
    expect(build.eventId, 'event-uuid');
  });

  test('only bundled fonts are used; others fall back to the system font', () {
    expect(resolveFont('montserrat', {'montserrat'}), 'Montserrat');
    expect(resolveFont('poppins', {'montserrat'}), isNull);
    expect(resolveFont(null, {'montserrat'}), isNull);
  });

  group('runtime configuration', () {
    late FakeApi api;
    late BrandedAppRepository repository;

    setUp(() async {
      api = FakeApi();
      final dio = Dio(BaseOptions(baseUrl: 'http://test/api/v1'))
        ..httpClientAdapter = api;
      final db = await openTestDatabase();
      await db.setMeta(BrandedAppRepository.cacheKey, null);
      repository = BrandedAppRepository(dio: dio, db: db);
    });

    test('is fetched, parsed and cached for offline use', () async {
      api.reply('GET', '/public/apps/zomerfest/config', 200, {
        'data': runtime(event: 'event-uuid'),
      });

      final live = (await repository.fetch('zomerfest'))!;
      expect(live.available, isTrue);
      expect(live.organizationId, 'org-uuid');
      expect(live.eventId, 'event-uuid');
      expect(live.brand.primary, const Color(0xFF112233));

      api.offline = true;
      final cached = (await repository.fetch('zomerfest'))!;
      expect(cached.appName, 'Zomerfest');
      expect(cached.eventId, 'event-uuid');
    });

    test('a suspended app is reported unavailable with its message', () async {
      api.reply('GET', '/public/apps/zomerfest/config', 200, {
        'data': runtime(available: false),
      });
      final config = (await repository.fetch('zomerfest'))!;
      expect(config.available, isFalse);
      expect(config.message, contains('niet beschikbaar'));
    });

    test('a retired app (404) is unavailable, even with a cache', () async {
      api.reply('GET', '/public/apps/zomerfest/config', 200, {
        'data': runtime(),
      });
      await repository.fetch('zomerfest');
      api.reply('GET', '/public/apps/zomerfest/config', 404, {
        'code': 'not_found',
      });
      final config = (await repository.fetch('zomerfest'))!;
      expect(config.available, isFalse);
    });

    test(
      'offline without a cache returns nothing (the build config is used)',
      () async {
        api.offline = true;
        expect(await repository.fetch('zomerfest'), isNull);
      },
    );
  });

  testWidgets('the unavailable page shows the operator message', (t) async {
    await t.pumpWidget(
      const MaterialApp(home: AppUnavailablePage(message: 'Even weg.')),
    );
    expect(find.text('Even weg.'), findsOneWidget);
  });
}
