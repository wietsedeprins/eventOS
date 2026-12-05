const eventId = '01a24632-239b-7d81-a20a-f9832d3b577a';
const p1 = '01a24632-0000-7000-8000-000000000001';
const p2 = '01a24632-0000-7000-8000-000000000002';
const p3 = '01a24632-0000-7000-8000-000000000003';
const artistA = '01a24632-0000-7000-8000-00000000000a';
const artistB = '01a24632-0000-7000-8000-00000000000b';
const stageMain = '01a24632-0000-7000-8000-0000000000a1';
const stageTent = '01a24632-0000-7000-8000-0000000000a2';

Map<String, dynamic> performanceJson(
  String id,
  String artist,
  String stage,
  String startUtc,
  String endUtc,
  String startLocal,
  String endLocal,
  String day, {
  String status = 'scheduled',
  String? changedAt,
}) => {
  'id': id,
  'artist': artist,
  'stage': stage,
  'starts_at': startUtc,
  'ends_at': endUtc,
  'starts_local': startLocal,
  'ends_local': endLocal,
  'day': day,
  'title': null,
  'description': null,
  'status': status,
  'changed_at': changedAt,
};

/// A small content bundle as served by GET /public/events/{id}/content.
Map<String, dynamic> contentJson({
  int version = 3,
  String etag = 'etag-3',
  List<Map<String, dynamic>>? performances,
  List<Map<String, dynamic>>? news,
}) => {
  'format': 1,
  'version': version,
  'etag': etag,
  'generated_at': '2027-07-01T10:00:00Z',
  'event': {
    'id': eventId,
    'name': 'Zomerklanken Festival 2027',
    'starts_at': '2027-07-09T12:00:00Z',
    'ends_at': '2027-07-11T21:59:00Z',
    'timezone': 'Europe/Brussels',
    'description': 'Driedaags muziekfestival.',
    'visitor_info': 'Deuren open om 14:00.',
    'location': {
      'venue': 'Citadelpark',
      'address_line': 'Citadelpark',
      'postal_code': '9000',
      'city': 'Gent',
      'country': 'BE',
    },
  },
  'default_locale': 'nl',
  'locales': ['nl', 'en'],
  'branding': {
    'display_name': 'Zomerklanken',
    'primary_color': '#B91C1C',
    'accent_color': '#F59E0B',
    'logo_url': null,
  },
  'contact': {
    'email': 'info@zomerklanken.example',
    'phone': '+32 9 123 45 67',
    'emergency_phone': '+32 9 765 43 21',
    'website': 'https://zomerklanken.example',
    'address': null,
    'hours': null,
    'socials': {},
  },
  'stages': [
    {
      'id': stageMain,
      'name': {'nl': 'Hoofdpodium', 'en': 'Main stage'},
      'description': null,
      'color': '#E11D48',
      'sort_order': 0,
    },
    {
      'id': stageTent,
      'name': {'nl': 'Bostent', 'en': 'Forest tent'},
      'description': null,
      'color': '#059669',
      'sort_order': 10,
    },
  ],
  'artists': [
    {
      'id': artistA,
      'name': 'De Nachtegalen',
      'bio': {'nl': 'Indiepop uit Gent.', 'en': 'Indie pop from Ghent.'},
      'genre': 'Indiepop',
      'country': 'BE',
      'image_url': null,
      'links': {'website': 'https://nachtegalen.example'},
    },
    {
      'id': artistB,
      'name': 'Lumen Collective',
      'bio': null,
      'genre': 'Electronic',
      'country': 'NL',
      'image_url': null,
      'links': {},
    },
  ],
  'performances':
      performances ??
      [
        performanceJson(
          p1,
          artistA,
          stageMain,
          '2027-07-09T19:00:00Z',
          '2027-07-09T20:15:00Z',
          '2027-07-09T21:00',
          '2027-07-09T22:15',
          '2027-07-09',
        ),
        performanceJson(
          p2,
          artistB,
          stageTent,
          '2027-07-09T23:00:00Z',
          '2027-07-10T00:30:00Z',
          '2027-07-10T01:00',
          '2027-07-10T02:30',
          '2027-07-09',
        ),
        performanceJson(
          p3,
          artistB,
          stageMain,
          '2027-07-10T18:00:00Z',
          '2027-07-10T19:00:00Z',
          '2027-07-10T20:00',
          '2027-07-10T21:00',
          '2027-07-10',
          status: 'cancelled',
          changedAt: '2027-07-05T10:00:00Z',
        ),
      ],
  'faq': [
    {
      'id': 'faq-1',
      'category': null,
      'question': {'nl': 'Mag ik eten meenemen?', 'en': 'Can I bring food?'},
      'answer': {'nl': 'Nee.', 'en': 'No.'},
      'sort_order': 10,
    },
  ],
  'info': [
    {
      'id': 'info-1',
      'category': 'getting_there',
      'title': {'nl': 'Bereikbaarheid'},
      'body': {'nl': 'Met de trein tot Gent-Sint-Pieters.'},
      'sort_order': 10,
    },
  ],
  'news':
      news ??
      [
        {
          'id': 'news-1',
          'title': {'nl': 'Timetable online', 'en': 'Timetable online'},
          'body': {'nl': 'Bekijk het programma.', 'en': 'Check the programme.'},
          'pinned': true,
          'published_at': '2027-07-01T08:00:00Z',
        },
      ],
};
