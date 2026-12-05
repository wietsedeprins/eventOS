import '../../events/domain/event.dart';
import 'wallet_snapshot.dart';

/// Status of the personal QR code as known by the server (never the secret).
class QrStatus {
  const QrStatus({
    required this.id,
    required this.status,
    this.blockedReason,
    this.linkedAt,
  });

  factory QrStatus.fromJson(Map<String, dynamic> json) => QrStatus(
    id: json['id'] as String,
    status: json['status'] as String,
    blockedReason: json['blocked_reason'] as String?,
    linkedAt: json['linked_at'] != null
        ? DateTime.parse(json['linked_at'] as String)
        : null,
  );

  final String id;
  final String status;
  final String? blockedReason;
  final DateTime? linkedAt;

  bool get isActive => status == 'active';
}

/// A wallet as returned by the API, with its signed snapshot.
class WalletInfo {
  const WalletInfo({
    required this.id,
    required this.currency,
    required this.status,
    required this.event,
    required this.snapshot,
    required this.json,
    this.qr,
  });

  factory WalletInfo.fromJson(Map<String, dynamic> json) => WalletInfo(
    id: json['id'] as String,
    currency: json['currency'] as String,
    status: json['status'] as String,
    event: EventInfo.fromJson(json['event'] as Map<String, dynamic>),
    snapshot: SignedSnapshot.fromJson(json['snapshot'] as Map<String, dynamic>),
    qr: json['qr'] is Map
        ? QrStatus.fromJson((json['qr'] as Map).cast<String, dynamic>())
        : null,
    json: json,
  );

  final String id;
  final String currency;
  final String status;
  final EventInfo event;
  final SignedSnapshot snapshot;
  final QrStatus? qr;
  final Map<String, dynamic> json;

  bool get isActive => status == 'active';
}

/// What the wallet screen shows: wallet info plus the verified balance, and where it came from.
class WalletView {
  const WalletView({
    required this.wallet,
    required this.balance,
    required this.fromCache,
    this.receivedAt,
  });

  final WalletInfo wallet;

  /// Null when no snapshot could be verified: the app then shows no amount at all.
  final VerifiedSnapshot? balance;
  final bool fromCache;
  final DateTime? receivedAt;
}

class WalletTransaction {
  const WalletTransaction({
    required this.id,
    required this.type,
    required this.occurredAt,
    required this.availableChange,
    required this.reservedChange,
    required this.currency,
    this.description,
  });

  factory WalletTransaction.fromJson(Map<String, dynamic> json) =>
      WalletTransaction(
        id: json['id'] as String,
        type: json['type'] as String,
        description: json['description'] as String?,
        occurredAt: DateTime.parse(json['occurred_at'] as String),
        availableChange: json['available_change'] as int,
        reservedChange: json['reserved_change'] as int,
        currency: json['currency'] as String,
      );

  final String id;
  final String type;
  final String? description;
  final DateTime occurredAt;
  final int availableChange;
  final int reservedChange;
  final String currency;

  String get label => switch (type) {
    'topup' => 'Opwaardering',
    'sale' => 'Aankoop',
    'refund' => 'Terugbetaling',
    'refund_reserved' => 'Terugbetaling aangevraagd',
    'sale_refund' => 'Aankoop teruggestort',
    'reversal' => 'Correctie',
    'deposit_return' => 'Waarborg terug',
    'offline_reservation' => 'Reservering offline betalen',
    'offline_release' => 'Reservering vrijgegeven',
    _ => 'Transactie',
  };
}

/// An online top-up. The wallet balance only changes once the payment provider
/// confirms the payment to the server; the app never adds credit itself.
class PreparedTopup {
  const PreparedTopup({
    required this.id,
    required this.amount,
    required this.currency,
    required this.status,
    this.expiresAt,
    this.checkoutUrl,
    this.paymentStatus,
    this.failureReason,
  });

  factory PreparedTopup.fromJson(Map<String, dynamic> json) {
    final payment = json['payment'] as Map<String, dynamic>?;
    return PreparedTopup(
      id: json['id'] as String,
      amount: json['amount'] as int,
      currency: json['currency'] as String,
      status: json['status'] as String,
      expiresAt: json['expires_at'] != null
          ? DateTime.parse(json['expires_at'] as String)
          : null,
      checkoutUrl: payment?['checkout_url'] as String?,
      paymentStatus: payment?['status'] as String?,
      failureReason: json['failure_reason'] as String?,
    );
  }

  final String id;
  final int amount;
  final String currency;

  /// pending | succeeded | failed | cancelled | expired
  final String status;
  final DateTime? expiresAt;

  /// The provider's hosted payment page (only while the payment is open).
  final String? checkoutUrl;
  final String? paymentStatus;
  final String? failureReason;

  bool get isOpen => status == 'pending' || status == 'prepared';
  bool get succeeded => status == 'succeeded';
}
