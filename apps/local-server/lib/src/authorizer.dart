import 'dart:convert';

import 'package:eventos_offline/eventos_offline.dart';

import 'config.dart';
import 'store.dart';

class Decision {
  Decision(this.status, this.body);

  final int status;
  final Map<String, Object?> body;

  bool get approved => status == 200;

  static Decision decline(int status, String code, String message, [Map<String, Object?> extra = const {}]) =>
      Decision(status, {'code': code, 'message': message, ...extra});
}

/// Authorizes wallet payments against offline allocations — the explicit offline payment
/// protocol (docs/OFFLINE-PROTOCOL.md §6). There is no other path to "paid":
///
///  1. the request is signed by an enrolled, active device (key from the signed config), for
///     the staff member signed in on it with their kassa-PIN, who may still work the terminal;
///  2. idempotent on tx: a repeat gets the stored authorization, another payload is refused;
///  3. the device chain (seq/prev) continues, the device clock is within tolerance;
///  4. the local server has heard from the cloud within max_offline_minutes;
///  5. every line matches the signed catalog of the terminal, the total is recomputed;
///  6. the QR code is a valid rotating EOS1 code of a wallet with an allocation;
///  7. limits: per payment, per wallet and per terminal on not-yet-synced amounts;
///  8. one active, unexpired allocation of that wallet covers the full amount — it is spent
///     down in the same SQLite write transaction (no budget can be used twice);
///  9. the authorization is appended to the hash-chained local ledger, signed (ES256) and
///     audited before it is returned.
/// Everything runs synchronously inside BEGIN IMMEDIATE: two terminals racing for the same
/// budget are serialized, the second sees the reduced remaining amount.
class Authorizer {
  Authorizer(this.store, this.serverKey, {DateTime Function()? clock}) : _clock = clock ?? DateTime.now;

  final Store store;
  final Es256 serverKey;
  final DateTime Function() _clock;
  LocalConfig? config;

  DateTime now() => _clock().toUtc();

  Map<String, Object?>? device(String uuid) {
    final rows = store.db.select('SELECT * FROM devices WHERE uuid = ?', [uuid]);
    return rows.isEmpty ? null : Map<String, Object?>.from(rows.first);
  }

  /// [deviceUuid] is the device authenticated by its client certificate (mTLS).
  Decision authorize(String deviceUuid, String payload, String signature) {
    final known = device(deviceUuid);
    if (known == null) {
      return Decision.decline(401, 'unknown_device', 'Onbekend toestel.');
    }
    if (!Es256.verify(known['public_key'] as String, payload, signature)) {
      store.audit('payment.declined', device: deviceUuid, detail: {'code': DeclineCode.invalidSignature});
      return Decision.decline(400, DeclineCode.invalidSignature, 'De handtekening van het toestel is ongeldig.');
    }
    final request = PaymentRequest.parse(payload);
    if (request == null || request.device != deviceUuid || request.terminal != known['terminal']) {
      return Decision.decline(400, DeclineCode.invalidRequest, 'Ongeldige betaalaanvraag.');
    }

    return store.immediate(() {
      // Re-read inside the write transaction: the chain head may have moved meanwhile.
      final device = this.device(deviceUuid)!;
      // 2. Idempotency: the tx uuid identifies the payment for good.
      final existing = store.db.select('SELECT device_payload, server_payload, server_signature, allocation FROM transactions WHERE tx = ?', [request.tx]);
      if (existing.isNotEmpty) {
        final row = existing.first;
        if (row['device_payload'] != payload) {
          store.audit('payment.declined', device: deviceUuid, tx: request.tx, detail: {'code': DeclineCode.txReused});
          return Decision.decline(409, DeclineCode.txReused, 'Deze transactie-id werd al gebruikt voor een andere betaling.');
        }
        final remaining = _remaining(row['allocation'] as String);
        return Decision(200, {
          'data': {
            'authorization': {'payload': row['server_payload'], 'signature': row['server_signature']},
            'remaining': remaining,
            'replay': true
          }
        });
      }

      final decline = _check(device, request);
      if (decline != null) {
        store.audit('payment.declined', device: deviceUuid, tx: request.tx, detail: {'code': decline.body['code'], 'amount': request.amount});
        return decline;
      }
      return _approve(request, payload, signature, device);
    });
  }

  Decision? _check(Map<String, Object?> device, PaymentRequest request) {
    final config = this.config;
    if (config == null || store.meta('server') == null) {
      return Decision.decline(503, DeclineCode.notConfigured, 'De Local Server heeft nog geen geldige configuratie.');
    }
    if (device['status'] != 'active') {
      return Decision.decline(403, DeclineCode.deviceRevoked, 'Dit toestel is ingetrokken.');
    }
    if (request.event != config.eventUuid || request.currency != config.currency) {
      return Decision.decline(400, DeclineCode.invalidRequest, 'Betaalaanvraag voor een ander evenement of een andere munt.');
    }
    // 1b. The cashier: signed in on this device (StaffAuth) and still allowed on the terminal.
    final staff = request.staff;
    final session = staff == null
        ? const []
        : store.db.select('SELECT 1 FROM staff_sessions WHERE device = ? AND staff = ? AND expires_at > ?', [request.device, staff, protocolTime(now())]);
    if (session.isEmpty) {
      return Decision.decline(401, DeclineCode.staffNotSignedIn, 'Geen medewerker aangemeld op dit toestel. Meld je opnieuw aan met je kassa-PIN.');
    }
    if (!config.staffFor(request.terminal).containsKey(staff)) {
      return Decision.decline(403, DeclineCode.staffNotAllowed, 'Deze medewerker mag niet (meer) aan deze terminal werken.');
    }
    // 3. Device chain and clock.
    if (request.seq != (device['last_seq'] as int) + 1 || request.prev != device['last_hash']) {
      return Decision.decline(409, DeclineCode.sequenceMismatch, 'Volgnummer van het toestel klopt niet.', {
        'expected': {'seq': (device['last_seq'] as int) + 1, 'prev': device['last_hash']},
      });
    }
    final at = parseProtocolTime(request.at)!;
    if (now().difference(at).inSeconds.abs() > config.clockSkewSeconds) {
      return Decision.decline(409, DeclineCode.clockSkew, 'De klok van het toestel wijkt te veel af.', {'server_time': protocolTime(now())});
    }
    // 4. Time limit without cloud contact.
    final contact = DateTime.tryParse(store.meta('last_cloud_contact') ?? '');
    if (contact == null || now().difference(contact).inMinutes >= config.maxOfflineMinutes) {
      return Decision.decline(503, DeclineCode.offlineTooLong,
          'De Local Server heeft te lang geen contact met EventOS Cloud gehad. Walletbetalingen zijn geblokkeerd tot de verbinding hersteld is.');
    }
    // 5. Prices from the signed catalog.
    if (!config.terminalActive(request.terminal)) {
      return Decision.decline(403, DeclineCode.terminalInactive, 'Deze terminal of dit verkooppunt is gedeactiveerd.');
    }
    final catalog = config.catalogFor(request.terminal);
    final seen = <String>{};
    for (final line in request.lines) {
      final item = catalog[line.product];
      if (item == null ||
          !seen.add(line.product) ||
          item['price'] != line.price ||
          item['unit'] != line.unit ||
          item['vat'] != line.vat ||
          item['deposit'] != line.deposit) {
        return Decision.decline(409, DeclineCode.priceMismatch, 'De prijzen zijn gewijzigd. Vernieuw de catalogus.', {'config_version': config.version});
      }
    }
    final totals = SaleCalculator.compute([for (final l in request.lines) SaleLine(quantity: l.qty, unitPrice: l.unit, vatRate: l.vat, deposit: l.deposit)]);
    if (totals.amount != request.amount) {
      return Decision.decline(409, DeclineCode.amountMismatch, 'Het totaal klopt niet met de catalogus.', {'amount': totals.amount});
    }
    if (request.amount > config.maxTransaction) {
      return Decision.decline(
          422, DeclineCode.limitTransaction, 'Dit bedrag is hoger dan toegelaten voor een offline betaling.', {'limit': config.maxTransaction});
    }
    return null;
  }

  Decision _approve(PaymentRequest request, String payload, String signature, Map<String, Object?> device) {
    final config = this.config!;
    // 6. Wallet from the rotating QR code.
    final parsed = QrCode.parse(request.qr);
    final media = parsed == null ? const [] : store.db.select('SELECT wallet, secret FROM media WHERE uuid = ?', [parsed.$1]);
    if (media.isEmpty) {
      return _declined(request, device, Decision.decline(402, DeclineCode.noOfflineBudget, 'Voor deze wallet is geen offline budget beschikbaar.'));
    }
    final unix = now().millisecondsSinceEpoch ~/ 1000;
    if (!QrCode.verify(request.qr, parsed!.$1, media.first['secret'] as String, unix)) {
      return _declined(request, device, Decision.decline(402, DeclineCode.invalidQr, 'Deze QR-code is ongeldig of verlopen.'));
    }
    final wallet = media.first['wallet'] as String;

    // 7. Limits on what is not yet confirmed by the cloud.
    int unsynced(String column, String value) =>
        store.db.select("SELECT COALESCE(SUM(amount), 0) AS s FROM transactions WHERE $column = ? AND sync_status = 'pending'", [value]).first['s'] as int;
    if (unsynced('wallet', wallet) + request.amount > config.maxWalletUnsynced) {
      return _declined(
          request, device, Decision.decline(429, DeclineCode.limitWallet, 'Limiet voor deze wallet bereikt tot de Local Server opnieuw synchroniseert.'));
    }
    if (unsynced('terminal', request.terminal) + request.amount > config.maxTerminalUnsynced) {
      return _declined(
          request, device, Decision.decline(429, DeclineCode.limitTerminal, 'Limiet voor deze terminal bereikt tot de Local Server opnieuw synchroniseert.'));
    }

    // 8. One allocation covers the whole payment (earliest expiry first).
    final nowText = protocolTime(now());
    final allocations = store.db.select(
        "SELECT uuid, amount, consumed FROM allocations WHERE wallet = ? AND status = 'active' AND expires_at > ? ORDER BY expires_at, uuid",
        [wallet, nowText]);
    final allocation = allocations.where((a) => (a['amount'] as int) - (a['consumed'] as int) >= request.amount).firstOrNull;
    if (allocation == null) {
      final total = allocations.fold<int>(0, (s, a) => s + (a['amount'] as int) - (a['consumed'] as int));
      return _declined(
          request, device, Decision.decline(402, DeclineCode.insufficientOfflineBudget, 'Onvoldoende offline budget voor deze wallet.', {'available': total}));
    }
    final remaining = (allocation['amount'] as int) - (allocation['consumed'] as int) - request.amount;

    // 9. Append to the local ledger.
    final seq = store.metaInt('server_seq') + 1;
    final auth = Authorization(
      tx: request.tx,
      event: config.eventUuid,
      server: store.meta('server')!,
      seq: seq,
      prev: store.meta('last_hash') ?? Protocol.genesis,
      request: sha256Hex(payload),
      allocation: allocation['uuid'] as String,
      wallet: wallet,
      amount: request.amount,
      remaining: remaining,
      at: nowText,
    );
    final serverPayload = auth.encode();
    final serverSignature = serverKey.sign(serverPayload);
    final recordHash = sha256Hex(serverPayload);

    store.db.execute('UPDATE allocations SET consumed = consumed + ?, tx_count = tx_count + 1 WHERE uuid = ?', [request.amount, allocation['uuid']]);
    store.db.execute(
      'INSERT INTO transactions (tx, device, terminal, wallet, allocation, amount, device_payload, device_signature, server_payload, server_signature, server_seq, record_hash, authorized_at) '
      'VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
      [
        request.tx,
        request.device,
        request.terminal,
        wallet,
        allocation['uuid'],
        request.amount,
        payload,
        signature,
        serverPayload,
        serverSignature,
        seq,
        recordHash,
        nowText
      ],
    );
    store.db
        .execute('UPDATE devices SET last_seq = ?, last_hash = ?, last_seen_at = ? WHERE uuid = ?', [request.seq, sha256Hex(payload), nowText, request.device]);
    store.setMeta('server_seq', '$seq');
    store.setMeta('last_hash', recordHash);
    store.audit('payment.authorized',
        device: request.device, tx: request.tx, detail: {'amount': request.amount, 'wallet': wallet, 'allocation': allocation['uuid'], 'seq': seq});

    return Decision(200, {
      'data': {
        'authorization': {'payload': serverPayload, 'signature': serverSignature},
        'remaining': remaining,
        'replay': false
      }
    });
  }

  Decision _declined(PaymentRequest request, Map<String, Object?> device, Decision decision) {
    store.audit('payment.declined', device: device['uuid'] as String, tx: request.tx, detail: {'code': decision.body['code'], 'amount': request.amount});
    return decision;
  }

  int _remaining(String allocation) {
    final row = store.db.select('SELECT amount - consumed AS r FROM allocations WHERE uuid = ?', [allocation]);
    return row.isEmpty ? 0 : row.first['r'] as int;
  }

  /// Snapshot for status pages and reconciliation.
  Map<String, Object?> summary() {
    final tx = store.db.select('SELECT sync_status, COUNT(*) AS n, COALESCE(SUM(amount), 0) AS total FROM transactions GROUP BY sync_status');
    final alloc = store.db
        .select('SELECT status, COUNT(*) AS n, COALESCE(SUM(amount), 0) AS amount, COALESCE(SUM(consumed), 0) AS consumed FROM allocations GROUP BY status');
    return {
      'server_seq': store.metaInt('server_seq'),
      'transactions': {
        for (final r in tx) r['sync_status'] as String: {'count': r['n'], 'amount': r['total']}
      },
      'allocations': {
        for (final r in alloc) r['status'] as String: {'count': r['n'], 'amount': r['amount'], 'consumed': r['consumed']}
      },
      'config_version': config?.version,
      'last_cloud_contact': store.meta('last_cloud_contact'),
    };
  }

  static String encodeDetail(Object? value) => jsonEncode(value);
}
