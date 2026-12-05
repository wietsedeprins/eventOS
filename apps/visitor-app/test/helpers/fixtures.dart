import 'dart:convert';
import 'dart:io';

import 'package:cryptography/cryptography.dart';

Map<String, dynamic> fixture(String name) =>
    jsonDecode(File('test/fixtures/$name').readAsStringSync())
        as Map<String, dynamic>;

Map<String, dynamic> eventJson({
  String id = '01a242fe-ec42-7512-a170-5fac11bec425',
  String name = 'Zomerklanken Festival 2027',
}) => {
  'id': id,
  'name': name,
  'description': 'Driedaags muziekfestival.',
  'visitor_info': 'Deuren open om 14:00.',
  'location': {
    'venue': 'Citadelpark',
    'address_line': 'Citadelpark',
    'postal_code': '9000',
    'city': 'Gent',
    'country': 'BE',
  },
  'starts_at': '2027-07-09T12:00:00Z',
  'ends_at': '2027-07-11T21:59:00Z',
  'timezone': 'Europe/Brussels',
  'currency': 'EUR',
  'status': 'published',
  'organizer': {
    'id': '01a242fe-ec21-7347-b5f3-96133d37c16c',
    'name': 'Zomerklanken',
  },
  'branding': {
    'display_name': 'Zomerklanken',
    'primary_color': '#E11D48',
    'accent_color': '#F59E0B',
    'logo_url': null,
  },
};

/// A wallet response whose snapshot is the shared, validly signed test vector.
Map<String, dynamic> walletJson({String? data, String? signature}) {
  final vector = fixture('snapshot-ed25519.json');
  return {
    'id': '01a242fe-ecea-71be-ac1b-97d000de447a',
    'currency': 'EUR',
    'status': 'active',
    'balance': {
      'available': 3200,
      'reserved_offline': 1000,
      'version': 5,
      'as_of': '2027-07-09T16:30:00Z',
    },
    'snapshot': {
      'data': data ?? vector['data'],
      'signature': signature ?? vector['signature'],
      'key_id': vector['key_id'],
      'algorithm': 'Ed25519',
    },
    'event': eventJson(),
    'qr': null,
    'created_at': '2027-07-01T10:00:00Z',
  };
}

Map<String, String> snapshotKeys() {
  final vector = fixture('snapshot-ed25519.json');
  return {vector['key_id'] as String: vector['public_key'] as String};
}

/// Signs like the backend does, with the test-vector key (seed = bytes 0..31).
Future<String> signWithTestKey(String data) async {
  final algorithm = Ed25519();
  final keyPair = await algorithm.newKeyPairFromSeed(
    List<int>.generate(32, (i) => i),
  );
  final signature = await algorithm.sign(utf8.encode(data), keyPair: keyPair);
  return base64Url.encode(signature.bytes).replaceAll('=', '');
}
