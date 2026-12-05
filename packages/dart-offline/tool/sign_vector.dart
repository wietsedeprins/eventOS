// Adds a Dart-made signature to an ES256 vector file (run once when regenerating vectors).
import 'dart:convert';
import 'dart:io';

import 'package:eventos_offline/eventos_offline.dart';

void main(List<String> args) {
  final file = File(args.first);
  final vector = jsonDecode(file.readAsStringSync()) as Map<String, dynamic>;
  final payload = (vector['record'] as Map)['device_payload'] as String;
  final key = Es256.generate();
  vector['dart_signed'] = {'public_key': key.publicKeyPem, 'message': payload, 'signature': key.sign(payload)};
  file.writeAsStringSync('${const JsonEncoder.withIndent('  ').convert(vector)}\n');
}
