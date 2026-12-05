import 'dart:convert';

/// Signed statement of a wallet balance as delivered by the server.
class SignedSnapshot {
  const SignedSnapshot({
    required this.data,
    required this.signature,
    required this.keyId,
  });

  factory SignedSnapshot.fromJson(Map<String, dynamic> json) => SignedSnapshot(
    data: json['data'] as String,
    signature: json['signature'] as String,
    keyId: json['key_id'] as String,
  );

  /// Exact JSON text that was signed. Never re-serialised.
  final String data;
  final String signature;
  final String keyId;
}

/// A wallet balance whose server signature has been verified.
///
/// Read-only by design: there is no copyWith or setter, and the only way to obtain
/// one is [SnapshotVerifier.verify]. The app never computes balances itself; it only
/// shows what the server signed.
class VerifiedSnapshot {
  VerifiedSnapshot.fromVerifiedData(this.signed)
    : _fields = jsonDecode(signed.data) as Map<String, dynamic> {
    if (_fields['v'] != 1) {
      throw const FormatException('Unknown snapshot version');
    }
  }

  final SignedSnapshot signed;
  final Map<String, dynamic> _fields;

  String get walletId => _fields['wallet_id'] as String;
  String get eventId => _fields['event_id'] as String;
  String get currency => _fields['currency'] as String;
  String get status => _fields['status'] as String;

  /// Spendable credit, in cents.
  int get available => _fields['available'] as int;

  /// Credit reserved for offline payments, in cents.
  int get reservedOffline => _fields['reserved_offline'] as int;

  int get version => _fields['version'] as int;
  DateTime get issuedAt => DateTime.parse(_fields['issued_at'] as String);

  int get total => available + reservedOffline;
}
