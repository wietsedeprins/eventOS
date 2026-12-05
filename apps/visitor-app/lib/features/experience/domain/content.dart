import 'package:material_ui/material_ui.dart' show Color;

import '../../../core/theme/brand_theme.dart';

/// Languages the app (and the content) supports.
const supportedContentLocales = ['nl', 'en', 'fr', 'de'];

/// Translatable text from the content bundle: one string per language.
class Tr {
  const Tr(this.values);

  factory Tr.fromJson(Object? json) => Tr(
    json is Map
        ? json.map((k, v) => MapEntry(k as String, (v ?? '') as String))
        : const {},
  );

  final Map<String, String> values;

  bool get isEmpty => values.values.every((v) => v.trim().isEmpty);

  /// The preferred language, else the event's default language, else any.
  String of(String locale, String fallback) {
    String? valid(String? s) => s != null && s.trim().isNotEmpty ? s : null;
    return valid(values[locale]) ??
        valid(values[fallback]) ??
        values.values.firstWhere((v) => v.trim().isNotEmpty, orElse: () => '');
  }
}

class Stage {
  const Stage({
    required this.id,
    required this.name,
    this.description,
    this.color,
    required this.sortOrder,
  });

  factory Stage.fromJson(Map<String, dynamic> j) => Stage(
    id: j['id'] as String,
    name: Tr.fromJson(j['name']),
    description: j['description'] == null
        ? null
        : Tr.fromJson(j['description']),
    color: parseHexColor(j['color'] as String?),
    sortOrder: (j['sort_order'] as num?)?.toInt() ?? 0,
  );

  final String id;
  final Tr name;
  final Tr? description;
  final Color? color;
  final int sortOrder;
}

class Artist {
  const Artist({
    required this.id,
    required this.name,
    this.bio,
    this.genre,
    this.country,
    this.imageUrl,
    this.links = const {},
  });

  factory Artist.fromJson(Map<String, dynamic> j) => Artist(
    id: j['id'] as String,
    name: j['name'] as String,
    bio: j['bio'] == null ? null : Tr.fromJson(j['bio']),
    genre: j['genre'] as String?,
    country: j['country'] as String?,
    imageUrl: j['image_url'] as String?,
    links:
        (j['links'] as Map?)?.map(
          (k, v) => MapEntry(k as String, v as String),
        ) ??
        const {},
  );

  final String id;
  final String name;
  final Tr? bio;
  final String? genre;
  final String? country;
  final String? imageUrl;
  final Map<String, String> links;
}

class Performance {
  const Performance({
    required this.id,
    required this.artistId,
    required this.stageId,
    required this.startsAt,
    required this.endsAt,
    required this.startsLocal,
    required this.endsLocal,
    required this.day,
    this.title,
    required this.cancelled,
    this.changedAt,
  });

  factory Performance.fromJson(Map<String, dynamic> j) => Performance(
    id: j['id'] as String,
    artistId: j['artist'] as String,
    stageId: j['stage'] as String,
    startsAt: DateTime.parse(j['starts_at'] as String),
    endsAt: DateTime.parse(j['ends_at'] as String),
    startsLocal:
        (j['starts_local'] as String?) ??
        (j['starts_at'] as String).substring(0, 16),
    endsLocal:
        (j['ends_local'] as String?) ??
        (j['ends_at'] as String).substring(0, 16),
    day: j['day'] as String,
    title: j['title'] == null ? null : Tr.fromJson(j['title']),
    cancelled: j['status'] == 'cancelled',
    changedAt: j['changed_at'] == null
        ? null
        : DateTime.parse(j['changed_at'] as String),
  );

  final String id;
  final String artistId;
  final String stageId;

  /// Instants (UTC), for "now playing".
  final DateTime startsAt;
  final DateTime endsAt;

  /// Wall-clock times in the event's time zone ("2027-07-09T21:00"), shown as-is.
  final String startsLocal;
  final String endsLocal;

  /// Festival day (YYYY-MM-DD); shows after midnight belong to the day before.
  final String day;
  final Tr? title;
  final bool cancelled;
  final DateTime? changedAt;

  String get startTime => startsLocal.substring(11, 16);
  String get endTime => endsLocal.substring(11, 16);

  bool isPlayingAt(DateTime now) =>
      !cancelled && !now.isBefore(startsAt) && now.isBefore(endsAt);
}

class FaqItem {
  const FaqItem({
    required this.id,
    this.category,
    required this.question,
    required this.answer,
  });

  factory FaqItem.fromJson(Map<String, dynamic> j) => FaqItem(
    id: j['id'] as String,
    category: j['category'] == null ? null : Tr.fromJson(j['category']),
    question: Tr.fromJson(j['question']),
    answer: Tr.fromJson(j['answer']),
  );

  final String id;
  final Tr? category;
  final Tr question;
  final Tr answer;
}

class InfoPage {
  const InfoPage({
    required this.id,
    required this.category,
    required this.title,
    required this.body,
  });

  factory InfoPage.fromJson(Map<String, dynamic> j) => InfoPage(
    id: j['id'] as String,
    category: j['category'] as String,
    title: Tr.fromJson(j['title']),
    body: Tr.fromJson(j['body']),
  );

  final String id;
  final String category;
  final Tr title;
  final Tr body;
}

class NewsPost {
  const NewsPost({
    required this.id,
    required this.title,
    required this.body,
    required this.pinned,
    required this.publishedAt,
  });

  factory NewsPost.fromJson(Map<String, dynamic> j) => NewsPost(
    id: j['id'] as String,
    title: Tr.fromJson(j['title']),
    body: Tr.fromJson(j['body']),
    pinned: j['pinned'] == true,
    publishedAt: DateTime.parse(j['published_at'] as String),
  );

  final String id;
  final Tr title;
  final Tr body;
  final bool pinned;
  final DateTime publishedAt;
}

class Contact {
  const Contact({
    this.email,
    this.phone,
    this.emergencyPhone,
    this.website,
    this.address,
    this.hours,
    this.socials = const {},
  });

  factory Contact.fromJson(Map<String, dynamic>? j) => j == null
      ? const Contact()
      : Contact(
          email: j['email'] as String?,
          phone: j['phone'] as String?,
          emergencyPhone: j['emergency_phone'] as String?,
          website: j['website'] as String?,
          address: j['address'] as String?,
          hours: j['hours'] as String?,
          socials:
              (j['socials'] as Map?)?.map(
                (k, v) => MapEntry(k as String, v as String),
              ) ??
              const {},
        );

  final String? email;
  final String? phone;
  final String? emergencyPhone;
  final String? website;
  final String? address;
  final String? hours;
  final Map<String, String> socials;

  bool get isEmpty =>
      email == null &&
      phone == null &&
      emergencyPhone == null &&
      website == null &&
      address == null &&
      socials.isEmpty;
}

/// Everything the visitor app shows about one event, downloaded as one bundle and kept
/// offline. Replaced as a whole on every successful sync.
class EventContent {
  EventContent({
    required this.eventId,
    required this.eventName,
    required this.timezone,
    required this.version,
    required this.defaultLocale,
    required this.locales,
    required this.brand,
    required this.contact,
    required this.stages,
    required this.artists,
    required this.performances,
    required this.faq,
    required this.info,
    required this.news,
    this.description,
    this.visitorInfo,
    this.locationText,
    required this.json,
  });

  factory EventContent.fromJson(Map<String, dynamic> j) {
    final event = (j['event'] as Map).cast<String, dynamic>();
    final location =
        (event['location'] as Map?)?.cast<String, dynamic>() ?? const {};
    List<T> list<T>(String key, T Function(Map<String, dynamic>) f) =>
        ((j[key] as List?) ?? const [])
            .map((e) => f((e as Map).cast<String, dynamic>()))
            .toList();
    return EventContent(
      eventId: event['id'] as String,
      eventName: event['name'] as String,
      timezone: event['timezone'] as String? ?? 'Europe/Brussels',
      description: event['description'] as String?,
      visitorInfo: event['visitor_info'] as String?,
      locationText: [
        location['venue'],
        location['address_line'] != location['venue']
            ? location['address_line']
            : null,
        [
          location['postal_code'],
          location['city'],
        ].whereType<String>().join(' '),
      ].whereType<String>().where((s) => s.trim().isNotEmpty).join('\n'),
      version: (j['version'] as num?)?.toInt() ?? 0,
      defaultLocale: j['default_locale'] as String? ?? 'nl',
      locales: ((j['locales'] as List?) ?? const ['nl']).cast<String>(),
      brand: Brand.fromJson(
        (j['branding'] as Map?)?.cast<String, dynamic>() ?? const {},
      ),
      contact: Contact.fromJson(
        (j['contact'] as Map?)?.cast<String, dynamic>(),
      ),
      stages: list('stages', Stage.fromJson)
        ..sort((a, b) => a.sortOrder.compareTo(b.sortOrder)),
      artists: list('artists', Artist.fromJson),
      performances: list('performances', Performance.fromJson)
        ..sort((a, b) => a.startsAt.compareTo(b.startsAt)),
      faq: list('faq', FaqItem.fromJson),
      info: list('info', InfoPage.fromJson),
      news: list('news', NewsPost.fromJson),
      json: j,
    );
  }

  final String eventId;
  final String eventName;
  final String timezone;
  final String? description;
  final String? visitorInfo;
  final String? locationText;
  final int version;
  final String defaultLocale;
  final List<String> locales;
  final Brand brand;
  final Contact contact;
  final List<Stage> stages;
  final List<Artist> artists;
  final List<Performance> performances;
  final List<FaqItem> faq;
  final List<InfoPage> info;
  final List<NewsPost> news;
  final Map<String, dynamic> json;

  /// Text in the visitor's language with the event's fallback.
  String t(Tr? value, String locale) =>
      value == null ? '' : value.of(locale, defaultLocale);

  Artist? artist(String id) => _artists[id];
  Stage? stage(String id) => _stages[id];

  late final Map<String, Artist> _artists = {for (final a in artists) a.id: a};
  late final Map<String, Stage> _stages = {for (final s in stages) s.id: s};

  /// Festival days that have performances, in order.
  List<String> get days =>
      performances.map((p) => p.day).toSet().toList()..sort();

  List<Performance> performancesOf(String artistId) =>
      performances.where((p) => p.artistId == artistId).toList();
}
