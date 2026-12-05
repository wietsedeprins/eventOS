import '../../../core/theme/brand_theme.dart';

class EventLocation {
  const EventLocation({
    this.venue,
    this.addressLine,
    this.postalCode,
    this.city,
    this.country,
  });

  factory EventLocation.fromJson(Map<String, dynamic> json) => EventLocation(
    venue: json['venue'] as String?,
    addressLine: json['address_line'] as String?,
    postalCode: json['postal_code'] as String?,
    city: json['city'] as String?,
    country: json['country'] as String?,
  );

  final String? venue;
  final String? addressLine;
  final String? postalCode;
  final String? city;
  final String? country;

  String get short =>
      [venue, city].whereType<String>().where((s) => s.isNotEmpty).join(', ');

  String get full => [
    venue,
    addressLine != venue ? addressLine : null,
    [postalCode, city].whereType<String>().join(' ').trim(),
  ].whereType<String>().where((s) => s.isNotEmpty).join('\n');
}

/// Public information about an event, as shown in the app (and cached offline).
class EventInfo {
  const EventInfo({
    required this.id,
    required this.name,
    required this.startsAt,
    required this.endsAt,
    required this.timezone,
    required this.currency,
    required this.status,
    required this.organizerName,
    required this.brand,
    required this.location,
    required this.json,
    this.description,
    this.visitorInfo,
  });

  factory EventInfo.fromJson(Map<String, dynamic> json) {
    final organizer =
        (json['organizer'] as Map?)?.cast<String, dynamic>() ?? const {};
    return EventInfo(
      id: json['id'] as String,
      name: json['name'] as String,
      description: json['description'] as String?,
      visitorInfo: json['visitor_info'] as String?,
      startsAt: DateTime.parse(json['starts_at'] as String),
      endsAt: DateTime.parse(json['ends_at'] as String),
      timezone: (json['timezone'] as String?) ?? 'Europe/Brussels',
      currency: (json['currency'] as String?) ?? 'EUR',
      status: (json['status'] as String?) ?? 'published',
      organizerName: (organizer['name'] as String?) ?? '',
      brand: Brand.fromJson(
        (json['branding'] as Map?)?.cast<String, dynamic>() ?? const {},
      ),
      location: EventLocation.fromJson(
        (json['location'] as Map?)?.cast<String, dynamic>() ?? const {},
      ),
      json: json,
    );
  }

  final String id;
  final String name;
  final String? description;
  final String? visitorInfo;
  final DateTime startsAt;
  final DateTime endsAt;
  final String timezone;
  final String currency;
  final String status;
  final String organizerName;
  final Brand brand;
  final EventLocation location;

  /// The original API representation (stored as-is in the offline cache).
  final Map<String, dynamic> json;

  bool get isLive => status == 'live';
}
