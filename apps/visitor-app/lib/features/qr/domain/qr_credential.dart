/// The personal QR secret of one wallet on this device. Lives in secure storage only.
class QrCredential {
  const QrCredential({
    required this.walletId,
    required this.mediumId,
    required this.secret,
    required this.issuedAt,
  });

  factory QrCredential.fromJson(Map<String, dynamic> json) => QrCredential(
    walletId: json['wallet_id'] as String,
    mediumId: json['medium_id'] as String,
    secret: json['secret'] as String,
    issuedAt: DateTime.parse(json['issued_at'] as String),
  );

  final String walletId;
  final String mediumId;
  final String secret;
  final DateTime issuedAt;

  Map<String, dynamic> toJson() => {
    'wallet_id': walletId,
    'medium_id': mediumId,
    'secret': secret,
    'issued_at': issuedAt.toUtc().toIso8601String(),
  };
}
