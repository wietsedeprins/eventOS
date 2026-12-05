// Integration test: device setup through the UI, and QR scanning — codes that are not EventOS
// wallet codes, forged and expired codes, a valid code, and (on Android/iOS) the real camera
// decoder reading a rendered QR image. Needs apps/local-server/tool/pos_test_env.dart.
import 'dart:io';
import 'dart:ui' as ui;

import 'package:eventos_pos/core/feedback.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:integration_test/integration_test.dart';
import 'package:material_ui/material_ui.dart';
import 'package:mobile_scanner/mobile_scanner.dart';
import 'package:qr_flutter/qr_flutter.dart';

import 'support/pos_harness.dart';

void main() {
  IntegrationTestWidgetsFlutterBinding.ensureInitialized();

  late TestEnv env;
  final pos = PosHarness();

  setUpAll(() async {
    env = await TestEnv.connect();
    await env.heal();
  });
  tearDownAll(pos.dispose);

  Future<void> toPayScreen(WidgetTester tester) async {
    await pumpUntil(tester, find.byKey(const Key('checkout')));
    final product = pos.state(tester).catalog!.products.first;
    await tester.tap(find.byKey(Key('product-${product.product}')));
    await tester.pump();
    await tester.tap(find.byKey(const Key('checkout')));
    await pumpUntil(tester, find.byKey(const Key('scan-hint')));
  }

  testWidgets('a manager sets up the device through the UI: event, point of sale, terminal, Local Server', (tester) async {
    await pos.launch(tester);
    await pumpUntil(tester, find.byKey(const Key('setup-login')));
    await tester.enterText(find.byKey(const Key('setup-cloud')), env.cloud.toString());
    await tester.enterText(find.byKey(const Key('setup-email')), env.manager['email'] as String);
    await tester.enterText(find.byKey(const Key('setup-password')), 'wrong-password');
    await tester.tap(find.byKey(const Key('setup-login')));
    await pumpUntil(tester, find.byKey(const Key('setup-error')));

    await tester.enterText(find.byKey(const Key('setup-password')), env.manager['password'] as String);
    await tester.tap(find.byKey(const Key('setup-login')));
    await pumpUntil(tester, find.byKey(Key('event-${env.event}')));
    await tester.tap(find.byKey(Key('event-${env.event}')));
    await pumpUntil(tester, find.text('Hoofdbar'));
    await tester.tap(find.text('Hoofdbar'));
    await pumpUntil(tester, find.text('Terminal 2'));
    await tester.tap(find.text('Terminal 2'));
    await pumpUntil(tester, find.byKey(const Key('setup-local-server')));
    await tester.enterText(find.byKey(const Key('setup-local-server')), env.localServer.toString());
    await tester.tap(find.byKey(const Key('setup-enroll')));

    await pos.signIn(tester, env.staff);
    await pumpUntil(tester, find.byKey(const Key('checkout')));
    expect(textOf(tester, find.byKey(const Key('terminal-id'))), 'Hoofdbar · Terminal 2');
    expect(pos.vault.values.values.single, startsWith('-----BEGIN'), reason: 'device key in the keystore, not in the database');
  });

  testWidgets('a code that is not an EventOS wallet QR is refused on the device, nothing is sent', (tester) async {
    pos.feedback.played.clear();
    await pos.launch(tester);
    await toPayScreen(tester);
    final before = await env.state();
    for (final code in ['https://example.com/promo', '5410000000000', 'EOS1:not-a-uuid:1:x']) {
      await pos.scan(tester, code);
      await pumpUntil(tester, find.text('Dit is geen EventOS-betaalcode'));
    }
    expect(pos.feedback.played, everyElement(FeedbackKind.declined));
    expect(find.byKey(const Key('scan-hint')), findsOneWidget, reason: 'still scanning');
    expect((await env.state())['authorized'], before['authorized']);
    expect(pos.controller(tester).history().where((t) => t.status == 'pending'), isEmpty);
  });

  testWidgets('a forged or expired wallet QR is declined by the Local Server', (tester) async {
    await pos.launch(tester);
    await toPayScreen(tester);
    final valid = await env.qr(0);
    final parts = valid.split(':'); // EOS1:<medium>:<step>:<mac>
    final mac = parts[3];
    final forged = [parts[0], parts[1], parts[2], '${mac.substring(0, 21)}${mac[21] == 'A' ? 'B' : 'A'}'].join(':');
    final expired = [parts[0], parts[1], '${int.parse(parts[2]) - 20}', mac].join(':');
    for (final code in [forged, expired]) {
      await pos.scan(tester, code);
      await pumpUntil(tester, find.byKey(const Key('result-declined')));
      expect(textOf(tester, find.byKey(const Key('result-reason'))), contains('QR-code ongeldig'));
      await tester.tap(find.byKey(const Key('scan-again')));
      await pumpUntil(tester, find.byKey(const Key('scan-hint')));
    }
  });

  testWidgets('a valid wallet QR pays', (tester) async {
    pos.feedback.played.clear();
    await pos.launch(tester);
    await toPayScreen(tester);
    await pos.scan(tester, await env.qr(1));
    await pumpUntil(tester, find.byKey(const Key('result-approved')));
    expect(pos.feedback.played, [FeedbackKind.scanned, FeedbackKind.approved]);
    await tester.tap(find.byKey(const Key('next-sale')));
    await pumpUntil(tester, find.byKey(const Key('checkout')));
  });

  // Needs the platform's barcode decoder for still images: the Android emulator and real
  // iPhones and iPads. Not on the host, and not on the iOS Simulator (mobile_scanner:
  // "Analyzing an image from a file is not supported on the iOS Simulator"). The test is left
  // out there rather than marked skip: with the skipped test, the iOS Simulator run in CI hung
  // until the job timed out.
  if (_hasStillImageDecoder) {
    testWidgets('the camera decoder reads the wallet QR from an image and the payment is approved', (tester) async {
      await pos.launch(tester);
      await toPayScreen(tester);
      final code = await env.qr(0);
      final file = File('${pos.dir.path}/wallet-qr.png')..writeAsBytesSync(await qrPng(code));
      final controller = MobileScannerController(formats: const [BarcodeFormat.qrCode]);
      final capture = await controller.analyzeImage(file.path, formats: const [BarcodeFormat.qrCode]);
      await controller.dispose();
      final decoded = capture?.barcodes.firstOrNull?.rawValue;
      expect(decoded, code, reason: 'the platform scanner (ML Kit / Vision) decodes the code');

      await pos.scan(tester, decoded!);
      await pumpUntil(tester, find.byKey(const Key('result-approved')));
    });
  }
}

bool get _hasStillImageDecoder => Platform.isAndroid || (Platform.isIOS && !_onIosSimulator);

/// True when the run targets the iOS Simulator. mobile_scanner decides that at compile time
/// (Swift `targetEnvironment(simulator)`), which Dart cannot see, so the runner says so with
/// `--dart-define=POS_TEST_IOS_SIMULATOR=true`.
bool get _onIosSimulator => Platform.isIOS && const bool.fromEnvironment('POS_TEST_IOS_SIMULATOR');

/// The code as a PNG like a printed or on-screen QR: dark modules on white with a quiet zone.
/// (QrPainter.toImageData leaves the background transparent and has no margin, which the
/// platform decoders do not read.)
Future<List<int>> qrPng(String data, {double size = 600, double margin = 80}) async {
  final side = size + 2 * margin;
  final recorder = ui.PictureRecorder();
  final canvas = Canvas(recorder)
    ..drawRect(Rect.fromLTWH(0, 0, side, side), Paint()..color = const Color(0xFFFFFFFF))
    ..translate(margin, margin);
  QrPainter(data: data, version: QrVersions.auto, gapless: true).paint(canvas, Size.square(size));
  final image = await recorder.endRecording().toImage(side.round(), side.round());
  final bytes = await image.toByteData(format: ui.ImageByteFormat.png);
  return bytes!.buffer.asUint8List();
}
