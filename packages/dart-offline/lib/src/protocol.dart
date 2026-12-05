import 'dart:convert';

import 'encoding.dart';
import 'uuid.dart';

/// Offline payment protocol v2 (docs/OFFLINE-PROTOCOL.md).
class Protocol {
  static const version = 2;

  /// prev of the first record of a chain.
  static const genesis = '0000000000000000000000000000000000000000000000000000000000000000';
}

/// A signed message: [payload] is the exact JSON text that was signed.
class Signed {
  const Signed(this.payload, this.signature);

  final String payload;
  final String signature;

  Map<String, dynamic> get json => jsonDecode(payload) as Map<String, dynamic>;

  Map<String, String> toJson() => {'payload': payload, 'signature': signature};

  static Signed? fromJson(Object? json) {
    if (json is! Map || json['payload'] is! String || json['signature'] is! String) return null;
    return Signed(json['payload'] as String, json['signature'] as String);
  }
}

/// One product line of a payment request, as priced from the signed config.
class PaymentLine {
  const PaymentLine({required this.product, required this.price, required this.qty, required this.unit, required this.vat, required this.deposit});

  final String product;
  final String price;
  final int qty;
  final int unit;
  final String vat;
  final int deposit;

  Map<String, Object> toJson() => {'product': product, 'price': price, 'qty': qty, 'unit': unit, 'vat': vat, 'deposit': deposit};

  static PaymentLine? fromJson(Object? j) {
    if (j is! Map) return null;
    final product = j['product'], price = j['price'], qty = j['qty'], unit = j['unit'], vat = j['vat'], deposit = j['deposit'];
    if (!isUuid(product) ||
        !isUuid(price) ||
        qty is! int ||
        qty < 1 ||
        qty > 100 ||
        unit is! int ||
        unit < 0 ||
        vat is! String ||
        deposit is! int ||
        deposit < 0) {
      return null;
    }
    return PaymentLine(product: product as String, price: price as String, qty: qty, unit: unit, vat: vat, deposit: deposit);
  }
}

/// The POS device's payment request (signed with the device key).
class PaymentRequest {
  PaymentRequest({
    required this.tx,
    required this.event,
    required this.device,
    required this.terminal,
    required this.seq,
    required this.prev,
    required this.at,
    required this.qr,
    required this.lines,
    required this.amount,
    required this.currency,
    this.staff,
  });

  final String tx;
  final String event;
  final String device;
  final String terminal;

  /// The staff member signed in on the device (the local server verified their kassa-PIN).
  /// Optional in the format so older records stay valid; the local server requires it.
  final String? staff;
  final int seq;
  final String prev;
  final String at;
  final String qr;
  final List<PaymentLine> lines;
  final int amount;
  final String currency;

  /// Field order is fixed so the same request always serializes to the same text.
  String encode() => jsonEncode({
        'v': Protocol.version,
        'type': 'payment',
        'tx': tx,
        'event': event,
        'device': device,
        'terminal': terminal,
        if (staff != null) 'staff': staff,
        'seq': seq,
        'prev': prev,
        'at': at,
        'qr': qr,
        'lines': [for (final l in lines) l.toJson()],
        'amount': amount,
        'currency': currency,
      });

  static PaymentRequest? parse(String payload) {
    final Object? j;
    try {
      j = jsonDecode(payload);
    } catch (_) {
      return null;
    }
    if (j is! Map || j['v'] != Protocol.version || j['type'] != 'payment') return null;
    final lines = j['lines'];
    if (!isUuid(j['tx']) || !isUuid(j['event']) || !isUuid(j['device']) || !isUuid(j['terminal'])) return null;
    if (j['seq'] is! int || (j['seq'] as int) < 1 || j['prev'] is! String || !RegExp(r'^[0-9a-f]{64}$').hasMatch(j['prev'] as String)) return null;
    if (parseProtocolTime(j['at']) == null || j['qr'] is! String || j['amount'] is! int || (j['amount'] as int) < 1 || j['currency'] is! String) return null;
    if (lines is! List || lines.isEmpty || lines.length > 50) return null;
    if (j.containsKey('staff') && !isUuid(j['staff'])) return null;
    final parsed = [for (final l in lines) PaymentLine.fromJson(l)];
    if (parsed.any((l) => l == null)) return null;
    return PaymentRequest(
      tx: j['tx'] as String,
      event: j['event'] as String,
      device: j['device'] as String,
      terminal: j['terminal'] as String,
      seq: j['seq'] as int,
      prev: j['prev'] as String,
      at: j['at'] as String,
      qr: j['qr'] as String,
      lines: parsed.cast<PaymentLine>(),
      amount: j['amount'] as int,
      currency: j['currency'] as String,
      staff: j['staff'] as String?,
    );
  }
}

/// The local server's authorization of a payment request (signed with the server key).
class Authorization {
  Authorization({
    required this.tx,
    required this.event,
    required this.server,
    required this.seq,
    required this.prev,
    required this.request,
    required this.allocation,
    required this.wallet,
    required this.amount,
    required this.remaining,
    required this.at,
  });

  final String tx;
  final String event;
  final String server;
  final int seq;
  final String prev;
  final String request;
  final String allocation;
  final String wallet;
  final int amount;
  final int remaining;
  final String at;

  String encode() => jsonEncode({
        'v': Protocol.version,
        'type': 'authorization',
        'tx': tx,
        'event': event,
        'server': server,
        'seq': seq,
        'prev': prev,
        'request': request,
        'allocation': allocation,
        'wallet': wallet,
        'amount': amount,
        'remaining': remaining,
        'at': at,
      });

  static Authorization? parse(String payload) {
    final Object? j;
    try {
      j = jsonDecode(payload);
    } catch (_) {
      return null;
    }
    if (j is! Map || j['v'] != Protocol.version || j['type'] != 'authorization') return null;
    if (!isUuid(j['tx']) ||
        !isUuid(j['server']) ||
        !isUuid(j['allocation']) ||
        !isUuid(j['wallet']) ||
        j['seq'] is! int ||
        j['amount'] is! int ||
        j['remaining'] is! int) {
      return null;
    }
    return Authorization(
      tx: j['tx'] as String,
      event: j['event'] as String,
      server: j['server'] as String,
      seq: j['seq'] as int,
      prev: j['prev'] as String,
      request: j['request'] as String,
      allocation: j['allocation'] as String,
      wallet: j['wallet'] as String,
      amount: j['amount'] as int,
      remaining: j['remaining'] as int,
      at: j['at'] as String,
    );
  }
}

/// Decline codes of the local API. Every one of them means: NOT paid. There is no fallback.
class DeclineCode {
  static const invalidSignature = 'invalid_signature';
  static const invalidRequest = 'invalid_request';
  static const txReused = 'tx_reused';
  static const sequenceMismatch = 'sequence_mismatch';
  static const clockSkew = 'clock_skew';
  static const priceMismatch = 'price_mismatch';
  static const amountMismatch = 'amount_mismatch';
  static const invalidQr = 'invalid_qr';
  static const noOfflineBudget = 'no_offline_budget';
  static const insufficientOfflineBudget = 'insufficient_offline_budget';
  static const limitTransaction = 'limit_transaction';
  static const limitWallet = 'limit_wallet_unsynced';
  static const limitTerminal = 'limit_terminal_unsynced';
  static const offlineTooLong = 'offline_too_long';
  static const notConfigured = 'not_configured';
  static const deviceRevoked = 'device_revoked';
  static const terminalInactive = 'terminal_inactive';
  static const staffNotSignedIn = 'staff_not_signed_in';
  static const staffNotAllowed = 'staff_not_allowed';
  static const invalidPin = 'invalid_pin';
  static const pinLocked = 'pin_locked';
}
