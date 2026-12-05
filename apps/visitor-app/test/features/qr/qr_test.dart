import 'package:dio/dio.dart';
import 'package:eventos_visitor/core/api/api_exception.dart';
import 'package:eventos_visitor/core/storage/secure_store.dart';
import 'package:eventos_visitor/features/qr/application/qr_controller.dart';
import 'package:eventos_visitor/features/qr/data/qr_repository.dart';
import 'package:eventos_visitor/features/qr/domain/qr_code_generator.dart';
import 'package:eventos_visitor/features/qr/domain/qr_credential.dart';
import 'package:eventos_visitor/features/qr/presentation/qr_page.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:material_ui/material_ui.dart';
import 'package:qr_flutter/qr_flutter.dart';

import '../../helpers/fake_api.dart';
import '../../helpers/fixtures.dart';
import '../../helpers/test_db.dart';

const walletId = '01a242fe-ecea-71be-ac1b-97d000de447a';

Map<String, dynamic> issued(String id, String secret) => {
  'data': {
    'id': id,
    'status': 'active',
    'blocked_reason': null,
    'linked_at': '2027-07-09T12:00:00Z',
    'secret': secret,
    'format': 'EOS1',
    'algorithm': 'HMAC-SHA256',
    'step_seconds': 30,
    'mac_bytes': 16,
  },
};

void main() {
  group('EOS1 code generator', () {
    const generator = QrCodeGenerator();

    test('matches the test vectors shared with the backend', () async {
      final vectors = fixture('qr-eos1.json');
      for (final v in vectors['vectors'] as List) {
        expect(
          await generator.generate(
            mediumId: vectors['medium_id'] as String,
            secret: vectors['secret'] as String,
            step: v['step'] as int,
          ),
          v['code'],
        );
      }
    });

    test('the code changes every 30 seconds', () async {
      final vectors = fixture('qr-eos1.json');
      final t = DateTime.fromMillisecondsSinceEpoch(
        58000000 * 30 * 1000,
        isUtc: true,
      );
      final secret = vectors['secret'] as String;
      final medium = vectors['medium_id'] as String;

      final a = await generator.codeAt(
        mediumId: medium,
        secret: secret,
        time: t,
      );
      final b = await generator.codeAt(
        mediumId: medium,
        secret: secret,
        time: t.add(const Duration(seconds: 29)),
      );
      final c = await generator.codeAt(
        mediumId: medium,
        secret: secret,
        time: t.add(const Duration(seconds: 30)),
      );

      expect(a, b);
      expect(a, isNot(c));
      expect(a, (vectors['vectors'] as List)[2]['code']);
      expect(
        QrCodeGenerator.secondsRemaining(t.add(const Duration(seconds: 10))),
        20,
      );
    });
  });

  group('QR management', () {
    late FakeApi api;
    late MemorySecureStore secure;
    late QrRepository repo;

    setUp(() {
      api = FakeApi();
      secure = MemorySecureStore();
      repo = QrRepository(
        dio: Dio(BaseOptions(baseUrl: 'https://api.test/api/v1'))
          ..httpClientAdapter = api,
        store: secure,
      );
    });

    test('issuing stores the secret in secure storage only', () async {
      api.reply(
        'POST',
        '/visitor/wallets/$walletId/qr',
        201,
        issued('m-1', 'c2VjcmV0LTE'),
      );
      final db = await openTestDatabase();
      addTearDown(db.close);

      final credential = await repo.issue(walletId);

      expect(credential.mediumId, 'm-1');
      expect((await repo.credential(walletId))!.secret, 'c2VjcmV0LTE');
      expect(secure.values.keys, ['qr.$walletId']);
      // Nothing about the QR secret ends up in SQLite.
      for (final table in [
        'events',
        'wallet_snapshots',
        'wallet_transactions',
        'meta',
      ]) {
        expect(await db.db.query(table), isEmpty);
      }
    });

    test('renewing replaces the stored secret', () async {
      api.reply(
        'POST',
        '/visitor/wallets/$walletId/qr',
        201,
        issued('m-1', 'c2VjcmV0LTE'),
      );
      await repo.issue(walletId);
      api.reply(
        'POST',
        '/visitor/wallets/$walletId/qr',
        201,
        issued('m-2', 'c2VjcmV0LTI'),
      );

      await repo.issue(walletId);

      final stored = (await repo.credential(walletId))!;
      expect(stored.mediumId, 'm-2');
      expect(stored.secret, 'c2VjcmV0LTI');
      expect(secure.values, hasLength(1));
    });

    test(
      'blocking a lost code tells the server and deletes the secret',
      () async {
        api.reply(
          'POST',
          '/visitor/wallets/$walletId/qr',
          201,
          issued('m-1', 'c2VjcmV0LTE'),
        );
        api.reply('POST', '/visitor/wallets/$walletId/qr/block', 200, {
          'data': {'id': 'm-1', 'status': 'blocked', 'blocked_reason': 'lost'},
        });
        await repo.issue(walletId);

        await repo.block(walletId, reason: 'lost');

        expect(
          (api.called('POST', '/qr/block').single.data as Map)['reason'],
          'lost',
        );
        expect(await repo.credential(walletId), isNull);
      },
    );

    test('blocking when the server already has no active code still clears the device', () async {
      secure.values['qr.$walletId'] =
          '{"wallet_id":"$walletId","medium_id":"m-1","secret":"x","issued_at":"2027-07-09T12:00:00Z"}';
      api.reply('POST', '/visitor/wallets/$walletId/qr/block', 409, {
        'code': 'no_active_qr',
        'title': 'Geen actieve QR-code.',
      });

      await repo.block(walletId);

      expect(await repo.credential(walletId), isNull);
    });

    test(
      'blocking offline fails and keeps the secret (nothing happens silently)',
      () async {
        api.reply(
          'POST',
          '/visitor/wallets/$walletId/qr',
          201,
          issued('m-1', 'c2VjcmV0LTE'),
        );
        await repo.issue(walletId);
        api.offline = true;

        await expectLater(
          repo.block(walletId),
          throwsA(
            isA<ApiException>().having(
              (e) => e.isNetworkError,
              'network',
              isTrue,
            ),
          ),
        );
        expect(await repo.credential(walletId), isNotNull);
      },
    );

    test('an unknown QR format is refused', () async {
      api.reply('POST', '/visitor/wallets/$walletId/qr', 201, {
        'data': {
          ...issued('m-1', 'eA')['data'] as Map<String, dynamic>,
          'format': 'EOS2',
        },
      });

      await expectLater(repo.issue(walletId), throwsA(isA<ApiException>()));
      expect(await repo.credential(walletId), isNull);
    });

    test('corrupt stored data is discarded', () async {
      secure.values['qr.$walletId'] = 'geen json';

      expect(await repo.credential(walletId), isNull);
      expect(secure.values, isEmpty);
    });

    test('logout removes every QR secret but nothing else', () async {
      secure.values['qr.a'] = '{}';
      secure.values['qr.b'] = '{}';
      secure.values['other'] = 'x';

      await repo.clearAll();

      expect(secure.values.keys, ['other']);
    });
  });

  group('QR controller', () {
    late FakeApi api;
    late MemorySecureStore secure;
    late ProviderContainer container;

    setUp(() {
      api = FakeApi();
      secure = MemorySecureStore();
      final repo = QrRepository(
        dio: Dio(BaseOptions(baseUrl: 'https://api.test/api/v1'))
          ..httpClientAdapter = api,
        store: secure,
      );
      container = ProviderContainer(
        overrides: [qrRepositoryProvider.overrideWithValue(repo)],
      );
      addTearDown(container.dispose);
      secure.values['qr.$walletId'] =
          '{"wallet_id":"$walletId","medium_id":"m-1","secret":"c2VjcmV0","issued_at":"2027-07-09T12:00:00Z"}';
    });

    test('a code blocked from another device is removed here too', () async {
      api.reply('GET', '/visitor/wallets/$walletId/qr', 200, {'data': null});
      final sub = container.listen(qrControllerProvider(walletId), (_, _) {});
      addTearDown(sub.close);

      final state = await container.read(qrControllerProvider(walletId).future);

      expect(state.credential, isNull);
      expect(state.checkedOnline, isTrue);
      expect(secure.values, isEmpty);
    });

    test('a code renewed on another device is removed here too', () async {
      api.reply('GET', '/visitor/wallets/$walletId/qr', 200, {
        'data': {'id': 'm-2', 'status': 'active'},
      });
      final sub = container.listen(qrControllerProvider(walletId), (_, _) {});
      addTearDown(sub.close);

      expect(
        (await container.read(qrControllerProvider(walletId).future))
            .credential,
        isNull,
      );
    });

    test('offline the stored code keeps working', () async {
      api.offline = true;
      final sub = container.listen(qrControllerProvider(walletId), (_, _) {});
      addTearDown(sub.close);

      final state = await container.read(qrControllerProvider(walletId).future);

      expect(state.credential?.mediumId, 'm-1');
      expect(state.checkedOnline, isFalse);
    });
  });

  testWidgets('the QR screen shows a rotating code generated locally', (
    tester,
  ) async {
    final vectors = fixture('qr-eos1.json');
    var now = DateTime.fromMillisecondsSinceEpoch(
      58000000 * 30 * 1000 + 5000,
      isUtc: true,
    );
    final credential = QrCredential(
      walletId: walletId,
      mediumId: vectors['medium_id'] as String,
      secret: vectors['secret'] as String,
      issuedAt: now,
    );

    await tester.runAsync(() async {
      await tester.pumpWidget(
        MaterialApp(
          home: Scaffold(
            body: RotatingQrCode(credential: credential, clock: () => now),
          ),
        ),
      );
      await Future<void>.delayed(const Duration(milliseconds: 50));
    });
    await tester.pump();

    final qr = tester.widget<QrImageView>(find.byType(QrImageView));
    expect(find.text('Nieuwe code over 25 s'), findsOneWidget);
    expect(find.byType(QrImageView), findsOneWidget);
    expect(qr.semanticsLabel, isNotNull);

    now = now.add(const Duration(seconds: 30));
    await tester.runAsync(() async {
      await tester.pump(const Duration(seconds: 1));
      await Future<void>.delayed(const Duration(milliseconds: 50));
    });
    await tester.pump();
    expect(find.byType(QrImageView), findsOneWidget);
    await tester.pumpWidget(const SizedBox());
  });
}
