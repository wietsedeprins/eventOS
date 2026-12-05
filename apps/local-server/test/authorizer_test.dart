import 'dart:convert';

import 'package:eventos_local_server/local_server.dart';
import 'package:eventos_offline/eventos_offline.dart';
import 'package:test/test.dart';

const event = '01a24600-0000-7000-8000-0000000000e1';
const server = '01a24600-0000-7000-8000-0000000000f1';
const wallet = '01a24600-0000-7000-8000-0000000000aa';
const medium = '01a24600-0000-7000-8000-0000000000ab';
const secret = 'AAECAwQFBgcICQoLDA0ODxAREhMUFRYXGBkaGxwdHh8';
const pils = '01a24600-0000-7000-8000-0000000000b1';
const pilsPrice = '01a24600-0000-7000-8000-0000000000c1';

class Pos {
  Pos(this.uuid, this.terminal) : key = Es256.generate();
  final String uuid;
  final String terminal;
  final Es256 key;
  int seq = 0;
  String prev = Protocol.genesis;

  ({String payload, String signature, PaymentRequest request}) request({int qty = 1, int? amount, String? qr, DateTime? at, String? tx, int unit = 300}) {
    final now = at ?? DateTime.now();
    final r = PaymentRequest(
      tx: tx ?? uuidV7(),
      event: event,
      device: uuid,
      terminal: terminal,
      seq: seq + 1,
      prev: prev,
      at: protocolTime(now),
      qr: qr ?? QrCode.generate(medium, secret, QrCode.step(now.millisecondsSinceEpoch ~/ 1000)),
      lines: [PaymentLine(product: pils, price: pilsPrice, qty: qty, unit: unit, vat: '21', deposit: 50)],
      amount: amount ?? qty * 350,
      currency: 'EUR',
    );
    final payload = r.encode();
    return (payload: payload, signature: key.sign(payload), request: r);
  }

  void approved(String payload) {
    seq++;
    prev = sha256Hex(payload);
  }
}

void main() {
  late Store store;
  late Authorizer auth;
  late Pos pos1, pos2;
  final terminal1 = '01a24600-0000-7000-8000-0000000000a1', terminal2 = '01a24600-0000-7000-8000-0000000000a2';

  Map<String, Object?> policy({int maxTx = 10000, int wallet = 10000, int terminal = 250000, int offline = 240}) => {
        'max_transaction_amount': maxTx,
        'wallet_allocation_amount': 15000,
        'max_wallet_unsynced_amount': wallet,
        'max_terminal_unsynced_amount': terminal,
        'allocation_ttl_minutes': 720,
        'max_offline_minutes': offline,
        'clock_skew_seconds': 120,
      };

  void configure(Map<String, Object?> p) {
    auth.config = LocalConfig('v1', {
      'event': {'uuid': event, 'currency': 'EUR', 'name': 'Test', 'status': 'live'},
      'policy': p,
      'points_of_sale': [
        {
          'uuid': 'pos',
          'name': 'Bar',
          'active': true,
          'terminals': [
            {'uuid': terminal1, 'name': 'T1', 'active': true},
            {'uuid': terminal2, 'name': 'T2', 'active': true}
          ],
          'catalog': [
            {'product': pils, 'name': 'Pils', 'price': pilsPrice, 'unit': 300, 'vat': '21', 'deposit': 50}
          ],
        },
      ],
      'devices': [],
    });
  }

  void addDevice(Pos pos) => store.db.execute(
      "INSERT INTO devices (uuid, terminal, name, status, fingerprint, public_key) VALUES (?, ?, 'POS', 'active', ?, ?)",
      [pos.uuid, pos.terminal, 'fp-${pos.uuid}', pos.key.publicKeyPem]);

  void addAllocation(String uuid, int amount, {DateTime? expires}) {
    store.db.execute('INSERT INTO allocations (uuid, wallet, amount, expires_at, grant_data, grant_signature, received_at) VALUES (?, ?, ?, ?, ?, ?, ?)',
        [uuid, wallet, amount, protocolTime(expires ?? DateTime.now().add(const Duration(hours: 1))), '{}', 'x', protocolTime(DateTime.now())]);
  }

  Decision pay(Pos pos, ({String payload, String signature, PaymentRequest request}) r) {
    final d = auth.authorize(pos.uuid, r.payload, r.signature);
    if (d.approved) pos.approved(r.payload);
    return d;
  }

  setUp(() {
    store = Store.memory();
    auth = Authorizer(store, Es256.generate());
    for (final e in {
      'server': server,
      'event': event,
      'server_seq': '0',
      'last_hash': Protocol.genesis,
      'last_cloud_contact': DateTime.now().toUtc().toIso8601String()
    }.entries) {
      store.setMeta(e.key, e.value);
    }
    store.db.execute('INSERT INTO media (uuid, wallet, secret) VALUES (?, ?, ?)', [medium, wallet, secret]);
    configure(policy());
    pos1 = Pos('01a24600-0000-7000-8000-0000000000d1', terminal1);
    pos2 = Pos('01a24600-0000-7000-8000-0000000000d2', terminal2);
    addDevice(pos1);
    addDevice(pos2);
    addAllocation('01a24600-0000-7000-8000-00000000a110', 1000);
  });

  tearDown(() => store.close());

  test('authorizes against the allocation, signs and chains the record', () {
    final r = pos1.request(qty: 2);
    final d = pay(pos1, r);
    expect(d.status, 200);
    final signed = Signed.fromJson((d.body['data'] as Map)['authorization'])!;
    final a = Authorization.parse(signed.payload)!;
    expect(Es256.verify(auth.serverKey.publicKeyPem, signed.payload, signed.signature), isTrue);
    expect([a.seq, a.prev, a.amount, a.remaining, a.request], [1, Protocol.genesis, 700, 300, sha256Hex(r.payload)]);
    expect(store.db.select('SELECT consumed FROM allocations').first['consumed'], 700);
    expect(store.meta('last_hash'), sha256Hex(signed.payload));
  });

  test('a repeated request returns the same authorization; a reused tx with other content is refused', () {
    final r = pos1.request();
    final first = pay(pos1, r);
    final again = auth.authorize(pos1.uuid, r.payload, r.signature);
    expect(again.status, 200);
    expect((again.body['data'] as Map)['replay'], isTrue);
    expect(((again.body['data'] as Map)['authorization'] as Map)['payload'], ((first.body['data'] as Map)['authorization'] as Map)['payload']);
    expect(store.db.select('SELECT consumed FROM allocations').first['consumed'], 350, reason: 'charged once');

    final reused = pos1.request(qty: 2, tx: r.request.tx);
    expect(auth.authorize(pos1.uuid, reused.payload, reused.signature).body['code'], DeclineCode.txReused);
  });

  test('no unlimited offline payments: the budget is a hard ceiling, also across terminals', () {
    expect(pay(pos1, pos1.request(qty: 2)).status, 200); // 700 of 1000
    final second = pay(pos2, pos2.request(qty: 1)); // 350 > 300 left
    expect(second.status, 402);
    expect(second.body['code'], DeclineCode.insufficientOfflineBudget);
    expect(second.body['available'], 300);
    expect(store.db.select('SELECT consumed FROM allocations').first['consumed'], 700);
  });

  test('without an allocation or with an expired one there is no wallet payment', () {
    store.db.execute('DELETE FROM allocations');
    expect(pay(pos1, pos1.request()).body['code'], DeclineCode.insufficientOfflineBudget);
    addAllocation('01a24600-0000-7000-8000-00000000a111', 5000, expires: DateTime.now().subtract(const Duration(minutes: 1)));
    expect(pay(pos1, pos1.request()).body['code'], DeclineCode.insufficientOfflineBudget);
    store.db.execute('DELETE FROM media');
    expect(pay(pos1, pos1.request()).body['code'], DeclineCode.noOfflineBudget);
  });

  test('limits per transaction, per wallet and per terminal', () {
    store.db.execute("UPDATE allocations SET amount = 100000");
    configure(policy(maxTx: 500));
    expect(pay(pos1, pos1.request(qty: 2)).body['code'], DeclineCode.limitTransaction);
    configure(policy(wallet: 1000));
    expect(pay(pos1, pos1.request(qty: 2)).status, 200);
    expect(pay(pos1, pos1.request(qty: 1)).body['code'], DeclineCode.limitWallet);
    store.db.execute("UPDATE transactions SET sync_status = 'synced'");
    expect(pay(pos1, pos1.request(qty: 1)).status, 200, reason: 'synced amounts no longer count');
    configure(policy(terminal: 400));
    expect(pay(pos1, pos1.request(qty: 1)).body['code'], DeclineCode.limitTerminal);
  });

  test('time limits: clock skew and too long without the cloud', () {
    expect(pay(pos1, pos1.request(at: DateTime.now().subtract(const Duration(minutes: 5)))).body['code'], DeclineCode.clockSkew);
    store.setMeta('last_cloud_contact', DateTime.now().toUtc().subtract(const Duration(hours: 5)).toIso8601String());
    final d = pay(pos1, pos1.request());
    expect(d.status, 503);
    expect(d.body['code'], DeclineCode.offlineTooLong);
  });

  test('signature, chain, prices and QR are enforced', () {
    final r = pos1.request();
    expect(auth.authorize(pos1.uuid, r.payload, Es256.generate().sign(r.payload)).body['code'], DeclineCode.invalidSignature);
    expect(auth.authorize(pos2.uuid, r.payload, r.signature).body['code'], DeclineCode.invalidSignature, reason: 'signed by another device');

    pos1.seq = 5;
    final gap = pay(pos1, pos1.request());
    expect(gap.body['code'], DeclineCode.sequenceMismatch);
    expect((gap.body['expected'] as Map)['seq'], 1);
    pos1.seq = 0;

    expect(pay(pos1, pos1.request(unit: 250, amount: 300)).body['code'], DeclineCode.priceMismatch);
    expect(pay(pos1, pos1.request(amount: 1)).body['code'], DeclineCode.amountMismatch);
    final stale = DateTime.now().subtract(const Duration(minutes: 3));
    expect(pay(pos1, pos1.request(qr: QrCode.generate(medium, secret, QrCode.step(stale.millisecondsSinceEpoch ~/ 1000)))).body['code'], DeclineCode.invalidQr);
    expect(
        pay(
                pos1,
                pos1.request(
                    qr: QrCode.generate(medium, 'BAECAwQFBgcICQoLDA0ODxAREhMUFRYXGBkaGxwdHh8', QrCode.step(DateTime.now().millisecondsSinceEpoch ~/ 1000))))
            .body['code'],
        DeclineCode.invalidQr);
    expect(pay(pos1, pos1.request()).status, 200, reason: 'declines do not consume the device chain');
  });

  test('a revoked device or missing config is refused, and every decision is audited', () {
    store.db.execute("UPDATE devices SET status = 'revoked' WHERE uuid = ?", [pos1.uuid]);
    expect(pay(pos1, pos1.request()).body['code'], DeclineCode.deviceRevoked);
    auth.config = null;
    expect(pay(pos2, pos2.request()).body['code'], DeclineCode.notConfigured);
    final actions = store.db.select('SELECT action, detail FROM audit_log').map((r) => '${r['action']} ${jsonDecode(r['detail'] as String)['code']}').toList();
    expect(actions, ['payment.declined device_revoked', 'payment.declined not_configured']);
  });
}
