/// Tokens of this installation. Kept in secure storage only.
class AuthTokens {
  const AuthTokens({
    required this.accessToken,
    required this.accessTokenExpiresAt,
    required this.refreshToken,
    required this.refreshTokenExpiresAt,
    required this.deviceId,
  });

  factory AuthTokens.fromJson(Map<String, dynamic> json) => AuthTokens(
    accessToken: json['access_token'] as String,
    accessTokenExpiresAt: DateTime.parse(
      json['access_token_expires_at'] as String,
    ),
    refreshToken: json['refresh_token'] as String,
    refreshTokenExpiresAt: DateTime.parse(
      json['refresh_token_expires_at'] as String,
    ),
    deviceId: json['device_id'] as String,
  );

  final String accessToken;
  final DateTime accessTokenExpiresAt;
  final String refreshToken;
  final DateTime refreshTokenExpiresAt;
  final String deviceId;

  /// Refresh a little before the server would refuse the token.
  bool accessTokenExpired([DateTime? now]) => !(now ?? DateTime.now()).isBefore(
    accessTokenExpiresAt.subtract(const Duration(seconds: 30)),
  );

  bool refreshTokenExpired([DateTime? now]) =>
      !(now ?? DateTime.now()).isBefore(refreshTokenExpiresAt);

  Map<String, dynamic> toJson() => {
    'access_token': accessToken,
    'access_token_expires_at': accessTokenExpiresAt.toUtc().toIso8601String(),
    'refresh_token': refreshToken,
    'refresh_token_expires_at': refreshTokenExpiresAt.toUtc().toIso8601String(),
    'device_id': deviceId,
  };
}
