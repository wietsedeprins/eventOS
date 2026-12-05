import 'dart:async';
import 'dart:io';

import 'package:flutter/foundation.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:intl/date_symbol_data_local.dart';
import 'package:material_ui/material_ui.dart';
import 'package:path_provider/path_provider.dart';

import 'app.dart';
import 'core/feedback.dart';
import 'core/key_vault.dart';
import 'core/log.dart';
import 'core/pos_controller.dart';
import 'core/qr_scanner.dart';

const _api = String.fromEnvironment('EVENTOS_API');

Future<void> main() async {
  WidgetsFlutterBinding.ensureInitialized();
  PosLog.install();
  // Crashes are logged without their payload (QR codes, amounts, tokens never reach a log).
  FlutterError.onError = (details) => PosLog.info('flutter.error', {'error': PosLog.redact(details.exceptionAsString())});
  PlatformDispatcher.instance.onError = (error, stack) {
    PosLog.info('platform.error', {'error': PosLog.redact(error.toString())});
    return true;
  };
  await initializeDateFormatting('nl');
  final support = await getApplicationSupportDirectory();
  final env = PosEnvironment(
    dataDir: Directory('${support.path}/eventos-pos'),
    vault: SecureKeyVault(),
    feedback: DeviceFeedback(),
    scanner: CameraQrSource(),
    cloudUri: _api.isEmpty ? null : Uri.parse(_api),
  );
  if (kDebugMode) PosLog.info('app.boot');
  runApp(ProviderScope(overrides: [posEnvironmentProvider.overrideWithValue(env)], child: const PosApp()));
}
