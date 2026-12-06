import 'dart:convert';
import 'dart:io';

import 'package:eventos_pos/app.dart';
import 'package:eventos_pos/core/cloud_setup_api.dart';
import 'package:eventos_pos/core/feedback.dart';
import 'package:eventos_pos/core/key_vault.dart';
import 'package:eventos_pos/core/log.dart';
import 'package:eventos_pos/core/pos_controller.dart';
import 'package:eventos_pos/core/qr_scanner.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:integration_test/integration_test.dart';
import 'package:intl/date_symbol_data_local.dart';
import 'package:material_ui/material_ui.dart';

/// The host as the app under test sees it: the Android emulator reaches the host's loopback as
/// 10.0.2.2; flutter-tester and the iOS simulator share it. Override with --dart-define.
String get testHost {
  const fromEnv = String.fromEnvironment('POS_TEST_HOST');
  if (fromEnv.isNotEmpty) return fromEnv;
  return Platform.isAndroid ? '10.0.2.2' : '127.0.0.1';
}

/// Upper bound for one integration test. IntegrationTestWidgetsFlutterBinding has no default
/// timeout, so a test stuck on an await would otherwise hang until CI cancels the job. The
/// slowest test takes well under a minute; the slowest test env call (POST /sync) gives up
/// after 60 seconds.
const Duration posTestTimeout = Duration(minutes: 3);

/// Every test file starts with this instead of IntegrationTestWidgetsFlutterBinding.ensureInitialized().
void ensurePosTestBinding() {
  IntegrationTestWidgetsFlutterBinding.ensureInitialized().defaultTestTimeout = const Timeout(posTestTimeout);
}

/// The control API of apps/local-server/tool/pos_test_env.dart.
class TestEnv {
  TestEnv._(this.config);

  static final Uri control = Uri.parse(
    const String.fromEnvironment('POS_TEST_ENV').isNotEmpty ? const String.fromEnvironment('POS_TEST_ENV') : 'http://$testHost:8790/',
  );

  final Map<String, dynamic> config;

  static Future<TestEnv> connect() async => TestEnv._(await _call('GET', 'env?host=$testHost') as Map<String, dynamic>);

  /// Fails instead of waiting forever when the test env is gone or stuck.
  static Future<Object?> _call(String method, String path) async {
    final client = HttpClient()..connectionTimeout = const Duration(seconds: 10);
    try {
      final req = await client.openUrl(method, control.resolve(path));
      final res = await req.close().timeout(const Duration(seconds: 90));
      final body = await res.transform(utf8.decoder).join().timeout(const Duration(seconds: 30));
      if (res.statusCode != 200) throw StateError('test env $method $path → ${res.statusCode} $body');
      return jsonDecode(body);
    } finally {
      client.close(force: true);
    }
  }

  Uri get cloud => Uri.parse(config['cloud'] as String);
  Uri get localServer => Uri.parse(config['local_server'] as String);
  Map<String, dynamic> get manager => config['manager'] as Map<String, dynamic>;
  Map<String, dynamic> get staff => config['staff'] as Map<String, dynamic>;
  Map<String, dynamic> get otherStaff => config['other_staff'] as Map<String, dynamic>;
  String get event => config['event'] as String;

  /// Wallet 0 and 1 hold € 500, wallet 2 only € 4.
  Future<String> qr(int wallet) async => ((await _call('GET', 'qr/$wallet')) as Map)['qr'] as String;
  Future<Map<String, dynamic>> wallet(int i) async => (await _call('GET', 'wallet/$i')) as Map<String, dynamic>;
  Future<Map<String, dynamic>> state() async => (await _call('GET', 'state')) as Map<String, dynamic>;
  Future<void> lan(String mode) => _call('POST', 'lan/$mode');
  Future<void> internet(String mode) => _call('POST', 'internet/$mode');
  Future<void> synced() => _call('POST', 'sync');

  /// Every link back up (tests must not leak a cut link into the next one).
  Future<void> heal() async {
    await lan('up');
    await internet('up');
  }
}

/// One POS installation: its own data directory and keystore, fake speaker, scanner fed by code.
class PosHarness {
  PosHarness({this.lockAfter = const Duration(minutes: 30)});

  final Duration lockAfter;
  final Directory dir = Directory.systemTemp.createTempSync('eventos-pos-it-');
  final MemoryKeyVault vault = MemoryKeyVault();
  final RecordingFeedback feedback = RecordingFeedback();
  final ManualQrSource scanner = ManualQrSource();

  static bool _initialized = false;

  PosEnvironment get environment => PosEnvironment(
    dataDir: dir,
    vault: vault,
    feedback: feedback,
    scanner: scanner,
    lockAfter: lockAfter,
    statusEvery: const Duration(seconds: 1),
    resultHold: const Duration(seconds: 30),
  );

  /// Starts the app (again): a cold start reads everything back from disk and the keystore.
  Future<void> launch(WidgetTester tester) async {
    if (!_initialized) {
      PosLog.install();
      await initializeDateFormatting('nl');
      _initialized = true;
    }
    if (!Platform.isAndroid && !Platform.isIOS) {
      // Host runs: a landscape POS tablet instead of the test default of 800×600.
      tester.view.physicalSize = const Size(1280, 800);
      tester.view.devicePixelRatio = 1;
    }
    await tester.pumpWidget(ProviderScope(key: UniqueKey(), overrides: [posEnvironmentProvider.overrideWithValue(environment)], child: const PosApp()));
    await tester.pump();
  }

  /// The app process dies: no shutdown, the widget tree (and the controller) is simply gone.
  Future<void> kill(WidgetTester tester) async {
    await tester.pumpWidget(const SizedBox());
    await tester.pump(const Duration(milliseconds: 200));
  }

  PosController controller(WidgetTester tester) => ProviderScope.containerOf(tester.element(find.byType(PosApp))).read(posControllerProvider.notifier);
  PosState state(WidgetTester tester) => ProviderScope.containerOf(tester.element(find.byType(PosApp))).read(posControllerProvider);

  /// Device setup without the UI (the setup UI itself is covered by qr_scanning_test).
  Future<void> enroll(WidgetTester tester, TestEnv env, {String pointOfSale = 'Hoofdbar'}) async {
    await pumpUntil(tester, find.byKey(const Key('setup-login')));
    final api = CloudSetupApi(env.cloud);
    await api.login(env.manager['email'] as String, env.manager['password'] as String);
    final org = (await api.organizations()).first;
    final terminals = await api.terminals(org.id, env.event);
    final terminal = terminals.firstWhere((t) => t.pointOfSaleName == pointOfSale);
    await controller(tester)
        .enroll(cloud: api, organization: org.id, event: env.event, terminal: terminal, name: 'IT ${dir.path.split('-').last}', localServer: env.localServer);
    await pumpUntil(tester, find.byKey(Key('staff-${env.staff['user']}')));
  }

  Future<void> signIn(WidgetTester tester, Map<String, dynamic> staff) async {
    await pumpUntil(tester, find.byKey(Key('staff-${staff['user']}')));
    await tester.tap(find.byKey(Key('staff-${staff['user']}')));
    await tester.pump();
    await typePin(tester, staff['pin'] as String);
  }

  Future<void> typePin(WidgetTester tester, String pin) async {
    for (final d in pin.split('')) {
      await pumpUntil(tester, find.byKey(Key('pin-$d')));
      await tester.ensureVisible(find.byKey(Key('pin-$d')));
      await tester.tap(find.byKey(Key('pin-$d')));
      await tester.pump(const Duration(milliseconds: 50));
    }
  }

  /// Scans [code] on the pay screen.
  Future<void> scan(WidgetTester tester, String code) async {
    await pumpUntil(tester, find.byKey(const Key('scan-hint')));
    scanner.scan(code);
    await tester.pump();
  }

  void dispose() {
    try {
      dir.deleteSync(recursive: true);
    } on Object {
      // best effort
    }
  }
}

/// Pumps frames in real time until [finder] matches (the app polls a real Local Server, so
/// pumpAndSettle would never settle).
Future<void> pumpUntil(WidgetTester tester, Finder finder, {Duration timeout = const Duration(seconds: 30)}) async {
  final deadline = DateTime.now().add(timeout);
  while (DateTime.now().isBefore(deadline)) {
    await tester.pump(const Duration(milliseconds: 100));
    if (finder.evaluate().isNotEmpty) {
      // Let a page transition finish before the test taps what it found.
      await tester.pump(const Duration(milliseconds: 500));
      return;
    }
    await Future<void>.delayed(const Duration(milliseconds: 100));
  }
  throw TestFailure('timed out waiting for $finder');
}

Future<void> pumpWhile(WidgetTester tester, bool Function() condition, {Duration timeout = const Duration(seconds: 30), String what = 'condition'}) async {
  final deadline = DateTime.now().add(timeout);
  while (DateTime.now().isBefore(deadline)) {
    await tester.pump(const Duration(milliseconds: 100));
    if (!condition()) return;
    await Future<void>.delayed(const Duration(milliseconds: 100));
  }
  throw TestFailure('timed out waiting for $what');
}

/// Back (the app runs in Dutch: the tooltip is 'Terug', which tester.pageBack does not know).
Future<void> back(WidgetTester tester) async {
  await tester.tap(find.byType(BackButton).last);
  await tester.pump(const Duration(milliseconds: 400));
}

String textOf(WidgetTester tester, Finder finder) {
  // During a route transition both pages are on screen: take the newest.
  final widget = tester.widgetList(finder).last;
  if (widget is Text) return widget.data ?? widget.textSpan?.toPlainText() ?? '';
  throw ArgumentError('not a Text: $widget');
}
