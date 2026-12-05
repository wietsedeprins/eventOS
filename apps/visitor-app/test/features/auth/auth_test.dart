import 'package:dio/dio.dart';
import 'package:eventos_visitor/core/api/api_client.dart';
import 'package:eventos_visitor/core/api/api_exception.dart';
import 'package:eventos_visitor/core/config/app_config.dart';
import 'package:eventos_visitor/core/router/app_router.dart';
import 'package:eventos_visitor/core/storage/secure_store.dart';
import 'package:eventos_visitor/features/auth/data/auth_repository.dart';
import 'package:eventos_visitor/features/auth/data/token_store.dart';
import 'package:eventos_visitor/features/auth/domain/auth_tokens.dart';
import 'package:flutter/foundation.dart';
import 'package:flutter_test/flutter_test.dart';

import '../../helpers/fake_api.dart';

void main() {
  late FakeApi api;
  late MemorySecureStore secure;
  late TokenStore tokens;
  late Dio dio;
  late AuthRepository repo;
  late int expiredCalls;

  setUp(() {
    api = FakeApi();
    secure = MemorySecureStore();
    tokens = TokenStore(secure);
    expiredCalls = 0;
    dio = createApiClient(
      config: const AppConfig(apiBaseUrl: 'https://api.test/api/v1'),
      tokens: tokens,
      adapter: api,
      onSessionExpired: () => expiredCalls++,
    );
    repo = AuthRepository(
      dio: dio,
      tokens: tokens,
      platform: TargetPlatform.android,
    );
  });

  group('login and registration', () {
    test(
      'login stores the tokens in secure storage and sends device info',
      () async {
        api.reply('POST', '/visitor/auth/login', 200, {
          'data': visitorJson,
          'auth': authJson(),
        });

        final visitor = await repo.login(
          email: ' bezoeker@eventos.test ',
          password: 'geheim',
        );

        expect(visitor.name, 'Noor Vermeulen');
        expect((await tokens.read())!.accessToken, 'access-1');
        expect(
          secure.values.keys,
          containsAll(['auth.tokens', 'auth.visitor']),
        );
        final body =
            api.called('POST', '/visitor/auth/login').single.data as Map;
        expect(body['email'], 'bezoeker@eventos.test');
        expect(body['device'], containsPair('platform', 'android'));
        // Public endpoint: no Authorization header.
        expect(api.requests.single.headers['Authorization'], isNull);
      },
    );

    test(
      'wrong credentials surface the server message and store nothing',
      () async {
        api.reply('POST', '/visitor/auth/login', 401, {
          'title': 'Ongeldige aanmeldgegevens.',
          'code': 'invalid_credentials',
          'status': 401,
        });

        await expectLater(
          repo.login(email: 'x@test.be', password: 'fout'),
          throwsA(
            isA<ApiException>()
                .having((e) => e.code, 'code', 'invalid_credentials')
                .having(
                  (e) => e.message,
                  'message',
                  'Ongeldige aanmeldgegevens.',
                ),
          ),
        );
        expect(secure.values, isEmpty);
      },
    );

    test(
      'register sends confirmation and terms, and maps validation errors',
      () async {
        api.reply('POST', '/visitor/auth/register', 422, {
          'title': 'De gegevens zijn ongeldig.',
          'code': 'validation_failed',
          'errors': {
            'email': ['Dit e-mailadres is al in gebruik.'],
          },
        });

        try {
          await repo.register(
            name: 'Noor',
            email: 'noor@test.be',
            password: 'een-sterk-wachtwoord',
            acceptTerms: true,
          );
          fail('should throw');
        } on ApiException catch (e) {
          expect(e.fieldErrors['email'], 'Dit e-mailadres is al in gebruik.');
        }
        final body =
            api.called('POST', '/visitor/auth/register').single.data as Map;
        expect(body['password_confirmation'], 'een-sterk-wachtwoord');
        expect(body['accept_terms'], isTrue);
      },
    );
  });

  group('tokens and refresh', () {
    setUp(() async {
      await tokens.save(AuthTokens.fromJson(authJson()));
    });

    test('authenticated calls carry the bearer token', () async {
      api.reply('GET', '/visitor/me', 200, {'data': visitorJson});

      await repo.currentVisitor();

      expect(
        api.called('GET', '/visitor/me').single.headers['Authorization'],
        'Bearer access-1',
      );
    });

    test(
      'a 401 refreshes the token once, rotates it and retries the request',
      () async {
        api.on(
          'GET',
          '/visitor/me',
          (r) => r.headers['Authorization'] == 'Bearer access-2'
              ? const FakeResponse(200, {'data': visitorJson})
              : const FakeResponse(401, {'code': 'unauthenticated'}),
        );
        api.on('POST', '/visitor/auth/refresh', (r) {
          expect((r.data as Map)['refresh_token'], 'refresh-1');
          return FakeResponse(200, {
            'auth': authJson(access: 'access-2', refresh: 'refresh-2'),
          });
        });

        final visitor = await repo.currentVisitor();

        expect(visitor?.email, 'bezoeker@eventos.test');
        expect(api.called('POST', '/visitor/auth/refresh'), hasLength(1));
        final stored = (await TokenStore(secure).read())!;
        expect(stored.accessToken, 'access-2');
        expect(stored.refreshToken, 'refresh-2');
      },
    );

    test(
      'an expired access token is refreshed before the request is sent',
      () async {
        await tokens.save(
          AuthTokens.fromJson(authJson(ttl: const Duration(seconds: -5))),
        );
        api.reply('POST', '/visitor/auth/refresh', 200, {
          'auth': authJson(access: 'access-2', refresh: 'refresh-2'),
        });
        api.reply('GET', '/visitor/me', 200, {'data': visitorJson});

        await repo.currentVisitor();

        expect(api.requests.first.uri.path, endsWith('/visitor/auth/refresh'));
        expect(
          api.called('GET', '/visitor/me').single.headers['Authorization'],
          'Bearer access-2',
        );
      },
    );

    test('concurrent 401s share a single refresh call', () async {
      api.on(
        'GET',
        '/visitor/me',
        (r) => r.headers['Authorization'] == 'Bearer access-2'
            ? const FakeResponse(200, {'data': visitorJson})
            : const FakeResponse(401),
      );
      api.reply('POST', '/visitor/auth/refresh', 200, {
        'auth': authJson(access: 'access-2', refresh: 'refresh-2'),
      });

      await Future.wait([
        repo.currentVisitor(),
        repo.currentVisitor(),
        repo.currentVisitor(),
      ]);

      expect(api.called('POST', '/visitor/auth/refresh'), hasLength(1));
    });

    test('a refused refresh ends the session and deletes the tokens', () async {
      api.reply('GET', '/visitor/me', 401);
      api.reply('POST', '/visitor/auth/refresh', 401, {
        'code': 'refresh_token_reused',
      });

      final visitor = await repo.currentVisitor();

      expect(visitor, isNull);
      expect(await tokens.read(), isNull);
      expect(secure.values.containsKey('auth.tokens'), isFalse);
      expect(expiredCalls, 1);
    });

    test('offline keeps the session and returns the stored visitor', () async {
      api.reply('GET', '/visitor/me', 200, {'data': visitorJson});
      await repo.currentVisitor();
      api.offline = true;

      final visitor = await repo.currentVisitor();

      expect(visitor?.name, 'Noor Vermeulen');
      expect(await tokens.read(), isNotNull);
      expect(expiredCalls, 0);
    });

    test(
      'logout revokes the device on the server and clears local tokens',
      () async {
        api.reply('POST', '/visitor/auth/logout', 204);

        await repo.logout();

        expect(
          api
              .called('POST', '/visitor/auth/logout')
              .single
              .headers['Authorization'],
          'Bearer access-1',
        );
        expect(await tokens.read(), isNull);
      },
    );

    test('logout while offline still clears local tokens', () async {
      api.offline = true;

      await repo.logout();

      expect(await tokens.read(), isNull);
    });
  });

  group('password reset', () {
    test('forgot and reset call the public endpoints', () async {
      api.reply('POST', '/visitor/auth/forgot-password', 202, {
        'message': 'ok',
      });
      api.reply('POST', '/visitor/auth/reset-password', 200, {'message': 'ok'});

      await repo.forgotPassword('noor@test.be');
      await repo.resetPassword(
        email: 'noor@test.be',
        token: ' abc ',
        password: 'nieuw-sterk-wachtwoord',
      );

      final body =
          api.called('POST', '/visitor/auth/reset-password').single.data as Map;
      expect(body, containsPair('token', 'abc'));
      expect(
        body,
        containsPair('password_confirmation', 'nieuw-sterk-wachtwoord'),
      );
      expect(
        api.requests.every((r) => r.headers['Authorization'] == null),
        isTrue,
      );
    });

    test('an invalid reset token is reported', () async {
      api.reply('POST', '/visitor/auth/reset-password', 422, {
        'title': 'Deze herstelcode is ongeldig of verlopen.',
        'code': 'invalid_reset_token',
      });

      expect(
        () => repo.resetPassword(
          email: 'noor@test.be',
          token: 'x',
          password: 'nieuw-sterk-wachtwoord',
        ),
        throwsA(
          isA<ApiException>().having(
            (e) => e.code,
            'code',
            'invalid_reset_token',
          ),
        ),
      );
    });
  });

  group('privacy (GDPR)', () {
    test('the export returns everything the server holds', () async {
      await tokens.save(AuthTokens.fromJson(authJson()));
      api.reply('GET', '/visitor/me/export', 200, {
        'format': 'eventos-visitor-export/1',
        'profile': {'email': 'bezoeker@eventos.test'},
        'wallets': [],
      });

      final export = await repo.exportData();

      expect(export['format'], 'eventos-visitor-export/1');
      expect(
        api.called('GET', '/visitor/me/export').single.headers['Authorization'],
        'Bearer access-1',
      );
    });

    test(
      'erasure is refused while money is owed and keeps the session',
      () async {
        await tokens.save(AuthTokens.fromJson(authJson()));
        api.reply('DELETE', '/visitor/me', 409, {
          'title': 'Je hebt nog saldo.',
          'code': 'wallet_balance_remaining',
          'status': 409,
        });

        await expectLater(
          repo.deleteAccount('geheim'),
          throwsA(
            isA<ApiException>().having(
              (e) => e.code,
              'code',
              'wallet_balance_remaining',
            ),
          ),
        );
        expect(await tokens.read(), isNotNull);
      },
    );

    test(
      'a successful erasure sends the password and clears the tokens',
      () async {
        await tokens.save(AuthTokens.fromJson(authJson()));
        api.reply('DELETE', '/visitor/me', 204);

        await repo.deleteAccount('geheim');

        expect(api.called('DELETE', '/visitor/me').single.data, {
          'password': 'geheim',
        });
        expect(await tokens.read(), isNull);
      },
    );
  });

  group('router guard', () {
    test('signed-out visitors can browse events and auth pages only', () {
      expect(
        authRedirect(loading: false, signedIn: false, path: '/events'),
        isNull,
      );
      expect(
        authRedirect(loading: false, signedIn: false, path: '/events/abc'),
        isNull,
      );
      expect(
        authRedirect(loading: false, signedIn: false, path: '/reset-password'),
        isNull,
      );
      expect(
        authRedirect(loading: false, signedIn: false, path: '/'),
        '/login',
      );
      expect(
        authRedirect(loading: false, signedIn: false, path: '/wallet/abc/qr'),
        '/login',
      );
    });

    test('signed-in visitors skip the login page', () {
      expect(authRedirect(loading: false, signedIn: true, path: '/login'), '/');
      expect(
        authRedirect(loading: false, signedIn: true, path: '/wallet/abc/qr'),
        isNull,
      );
      expect(
        authRedirect(loading: true, signedIn: false, path: '/'),
        '/splash',
      );
    });
  });
}
