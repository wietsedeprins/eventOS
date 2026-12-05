import 'dart:convert';

import 'package:dio/dio.dart';
import 'package:eventos_visitor/core/storage/local_database.dart';
import 'package:eventos_visitor/features/events/data/events_repository.dart';
import 'package:eventos_visitor/features/wallet/data/snapshot_verifier.dart';
import 'package:eventos_visitor/features/wallet/data/wallet_repository.dart';
import 'package:eventos_visitor/features/wallet/domain/wallet_snapshot.dart';
import 'package:flutter_test/flutter_test.dart';

import '../helpers/fake_api.dart';
import '../helpers/fixtures.dart';
import '../helpers/test_db.dart';

void main() {
  late FakeApi api;
  late Dio dio;
  late LocalDatabase db;

  setUp(() async {
    api = FakeApi();
    dio = Dio(BaseOptions(baseUrl: 'https://api.test/api/v1'))
      ..httpClientAdapter = api;
    db = await openTestDatabase();
  });

  tearDown(() => db.close());

  group('event information', () {
    test('events fetched online stay available offline', () async {
      final repo = EventsRepository(dio: dio, db: db);
      api.reply('GET', '/public/events', 200, {
        'data': [
          eventJson(),
          eventJson(
            id: '01a242fe-edb5-74b4-9b78-fc30983b1da5',
            name: 'Stadsfeesten Noord 2027',
          ),
        ],
      });

      final online = await repo.list();
      expect(online.fromCache, isFalse);
      expect(online.value, hasLength(2));

      api.offline = true;
      final offline = await repo.list();
      expect(offline.fromCache, isTrue);
      expect(
        offline.value.map((e) => e.name),
        containsAll(['Zomerklanken Festival 2027', 'Stadsfeesten Noord 2027']),
      );
      expect(offline.cachedAt, isNotNull);

      final detail = await repo.get('01a242fe-ec42-7512-a170-5fac11bec425');
      expect(detail.fromCache, isTrue);
      expect(detail.value.visitorInfo, 'Deuren open om 14:00.');
      expect(detail.value.brand.primary.toARGB32(), 0xFFE11D48);

      // Offline search works on the cache.
      expect(
        (await repo.list(query: 'stadsfeesten')).value.single.name,
        'Stadsfeesten Noord 2027',
      );
    });

    test(
      'an event that is no longer public is removed from the cache',
      () async {
        final repo = EventsRepository(dio: dio, db: db);
        api.reply('GET', '/public/events', 200, {
          'data': [eventJson()],
        });
        await repo.list();
        api.reply(
          'GET',
          '/public/events/01a242fe-ec42-7512-a170-5fac11bec425',
          404,
          {'code': 'not_found'},
        );

        await expectLater(
          repo.get('01a242fe-ec42-7512-a170-5fac11bec425'),
          throwsA(anything),
        );
        expect(
          await repo.cachedEvent('01a242fe-ec42-7512-a170-5fac11bec425'),
          isNull,
        );
      },
    );

    test(
      'the selected event survives restarts and logout keeps public data',
      () async {
        final repo = EventsRepository(dio: dio, db: db);
        api.reply('GET', '/public/events', 200, {
          'data': [eventJson()],
        });
        await repo.list();
        await repo.setSelectedEventId('01a242fe-ec42-7512-a170-5fac11bec425');

        expect(
          await repo.selectedEventId(),
          '01a242fe-ec42-7512-a170-5fac11bec425',
        );

        await db.clearPersonalData();
        expect(await repo.selectedEventId(), isNull);
        expect(await repo.cachedEvents(), hasLength(1));
      },
    );
  });

  group('wallet snapshot', () {
    WalletRepository walletRepo() =>
        WalletRepository(dio: dio, db: db, pinnedKeys: snapshotKeys());

    test('the last verified snapshot is shown offline', () async {
      api.reply('GET', '/visitor/wallets', 200, {
        'data': [walletJson()],
      });
      final repo = walletRepo();

      final online = await repo.list();
      expect(online.single.balance!.available, 3200);
      expect(online.single.balance!.reservedOffline, 1000);
      expect(online.single.fromCache, isFalse);

      api.offline = true;
      final offline = await walletRepo().list();
      expect(offline.single.fromCache, isTrue);
      expect(offline.single.balance!.available, 3200);
      expect(offline.single.balance!.reservedOffline, 1000);
      expect(offline.single.receivedAt, isNotNull);
    });

    test('an unsigned or tampered snapshot is never shown or stored', () async {
      final vector = fixture('snapshot-ed25519.json');
      final tampered = (vector['data'] as String).replaceFirst(
        '"available":3200',
        '"available":99900',
      );
      api.reply('GET', '/visitor/wallets', 200, {
        'data': [walletJson(data: tampered)],
      });

      final views = await walletRepo().list();

      expect(
        views.single.balance,
        isNull,
        reason: 'the unsigned balance field must be ignored',
      );
      expect(await db.db.query('wallet_snapshots'), isEmpty);
    });

    test(
      'a snapshot edited in the local database is rejected and deleted',
      () async {
        api.reply('GET', '/visitor/wallets', 200, {
          'data': [walletJson()],
        });
        await walletRepo().list();

        // Someone with access to the device raises the stored balance.
        final row = (await db.db.query('wallet_snapshots')).single;
        await db.db.update(
          'wallet_snapshots',
          {
            'data': (row['data'] as String).replaceFirst(
              '"available":3200',
              '"available":99900',
            ),
          },
          where: 'wallet_id = ?',
          whereArgs: [row['wallet_id']],
        );

        api.offline = true;
        final offline = await walletRepo().list();

        expect(offline, isEmpty);
        expect(await db.db.query('wallet_snapshots'), isEmpty);
      },
    );

    test('a snapshot of another wallet cannot be swapped in', () async {
      final other = walletJson()
        ..['id'] = '01a24300-0000-7000-8000-000000000000';
      api.reply('GET', '/visitor/wallets', 200, {
        'data': [other],
      });

      expect((await walletRepo().list()).single.balance, isNull);
    });

    test('an older snapshot never replaces a newer one', () async {
      final vector = fixture('snapshot-ed25519.json');
      final newer = (vector['data'] as String)
          .replaceFirst('"version":5', '"version":9')
          .replaceFirst('"available":3200', '"available":2500');
      api.reply('GET', '/visitor/wallets', 200, {
        'data': [
          walletJson(data: newer, signature: await signWithTestKey(newer)),
        ],
      });
      final repo = walletRepo();
      expect((await repo.list()).single.balance!.version, 9);

      // A delayed/replayed response with the older (but validly signed) snapshot.
      api.reply('GET', '/visitor/wallets', 200, {
        'data': [walletJson()],
      });
      final again = await repo.list();

      expect(again.single.balance!.version, 9);
      expect(again.single.balance!.available, 2500);
    });

    test(
      'snapshots are verified with Ed25519 against the shared test vector',
      () async {
        final vector = fixture('snapshot-ed25519.json');
        final verifier = SnapshotVerifier(snapshotKeys());
        final walletInfo = walletJson()['snapshot'] as Map<String, dynamic>;

        final ok = await verifier.verify(SignedSnapshot.fromJson(walletInfo));
        expect(ok?.available, 3200);
        expect(
          await SnapshotVerifier({})
              .verify(SignedSnapshot.fromJson(walletInfo)),
          isNull,
          reason: 'unknown key',
        );
        expect(
          await verifier.verify(
            SignedSnapshot.fromJson({
              ...walletInfo,
              'signature': (vector['signature'] as String).replaceRange(
                0,
                2,
                'AA',
              ),
            }),
          ),
          isNull,
        );
      },
    );

    test('transaction history is cached for offline use', () async {
      api.reply(
        'GET',
        '/visitor/wallets/01a242fe-ecea-71be-ac1b-97d000de447a/transactions',
        200,
        {
          'data': [
            {
              'id': 'e2',
              'type': 'sale',
              'description': 'Bar 1',
              'occurred_at': '2027-07-09T13:40:00.000Z',
              'available_change': -900,
              'reserved_change': 0,
              'currency': 'EUR',
            },
            {
              'id': 'e1',
              'type': 'topup',
              'description': 'Online',
              'occurred_at': '2027-07-09T11:12:00.000Z',
              'available_change': 5000,
              'reserved_change': 0,
              'currency': 'EUR',
            },
          ],
          'meta': {'next_before': null},
        },
      );
      final repo = walletRepo();
      await repo.transactions('01a242fe-ecea-71be-ac1b-97d000de447a');

      api.offline = true;
      final offline = await repo.transactions(
        '01a242fe-ecea-71be-ac1b-97d000de447a',
      );

      expect(offline.fromCache, isTrue);
      expect(offline.items.map((t) => t.id), ['e2', 'e1']);
      expect(offline.items.first.availableChange, -900);
    });

    test('preparing a top-up sends the idempotency key and does not touch the stored balance', () async {
      api.reply('GET', '/visitor/wallets', 200, {
        'data': [walletJson()],
      });
      api.reply(
        'POST',
        '/visitor/wallets/01a242fe-ecea-71be-ac1b-97d000de447a/topups',
        201,
        {
          'data': {
            'id': 't1',
            'amount': 2500,
            'currency': 'EUR',
            'status': 'prepared',
            'expires_at': '2027-07-09T17:00:00Z',
          },
        },
      );
      final repo = walletRepo();
      await repo.list();
      final before = jsonEncode(await db.db.query('wallet_snapshots'));

      final topup = await repo.prepareTopup(
        '01a242fe-ecea-71be-ac1b-97d000de447a',
        amount: 2500,
        idempotencyKey: 'app-key-123456789012',
      );

      expect(topup.status, 'prepared');
      expect(
        api.called('POST', '/topups').single.headers['Idempotency-Key'],
        'app-key-123456789012',
      );
      expect(jsonEncode(await db.db.query('wallet_snapshots')), before);
    });

    test('logout removes wallets and history from the device', () async {
      api.reply('GET', '/visitor/wallets', 200, {
        'data': [walletJson()],
      });
      await walletRepo().list();

      await db.clearPersonalData();

      expect(await db.db.query('wallet_snapshots'), isEmpty);
      expect(await db.db.query('wallet_transactions'), isEmpty);
    });
  });
}
