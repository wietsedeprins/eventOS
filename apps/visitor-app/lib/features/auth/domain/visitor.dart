class Visitor {
  const Visitor({
    required this.id,
    required this.name,
    required this.email,
    required this.locale,
    this.emailVerified = false,
  });

  factory Visitor.fromJson(Map<String, dynamic> json) => Visitor(
    id: json['id'] as String,
    name: json['name'] as String,
    email: json['email'] as String,
    locale: (json['locale'] as String?) ?? 'nl',
    emailVerified: (json['email_verified'] as bool?) ?? false,
  );

  final String id;
  final String name;
  final String email;
  final String locale;
  final bool emailVerified;

  Map<String, dynamic> toJson() => {
    'id': id,
    'name': name,
    'email': email,
    'locale': locale,
    'email_verified': emailVerified,
  };
}

class VisitorDeviceInfo {
  const VisitorDeviceInfo({
    required this.id,
    required this.name,
    required this.platform,
    required this.current,
    this.lastSeenAt,
  });

  factory VisitorDeviceInfo.fromJson(Map<String, dynamic> json) =>
      VisitorDeviceInfo(
        id: json['id'] as String,
        name: (json['name'] as String?) ?? 'Onbekend toestel',
        platform: (json['platform'] as String?) ?? 'other',
        current: (json['current'] as bool?) ?? false,
        lastSeenAt: json['last_seen_at'] != null
            ? DateTime.parse(json['last_seen_at'] as String)
            : null,
      );

  final String id;
  final String name;
  final String platform;
  final bool current;
  final DateTime? lastSeenAt;
}
