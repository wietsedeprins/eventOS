import 'dart:async';
import 'dart:convert';
import 'dart:io';

import 'package:eventos_offline/eventos_offline.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';

import 'catalog.dart';
import 'cloud_setup_api.dart';
import 'feedback.dart';
import 'key_vault.dart';
import 'log.dart';
import 'qr_scanner.dart';

/// Everything the app gets from its platform; tests override it.
class PosEnvironment {
  PosEnvironment({
    required this.dataDir,
    required this.vault,
    required this.feedback,
    required this.scanner,
    this.lockAfter = const Duration(minutes: 2),
    this.statusEvery = const Duration(seconds: 5),
    this.resultHold = const Duration(seconds: 3),
    this.cloudUri,
  });

  final Directory dataDir;
  final KeyVault vault;
  final PaymentFeedback feedback;
  final QrSource scanner;

  /// Inactivity before the app locks itself.
  final Duration lockAfter;
  final Duration statusEvery;

  /// How long an approved payment stays on screen before the next sale starts.
  final Duration resultHold;

  /// Prefilled in the setup screen.
  final Uri? cloudUri;

  String get dbPath => '${dataDir.path}/pos.db';
}

final posEnvironmentProvider = Provider<PosEnvironment>((ref) => throw UnimplementedError('override in main()'));

enum Phase { loading, setup, keyMissing, recovery, login, locked, ready }

/// How the device reaches its Local Server, and how the Local Server reaches the cloud.
class LinkStatus {
  const LinkStatus({this.reachable = true, this.mode = 'online', this.unsynced = 0, this.lastCloudContact, this.checkedAt});

  /// The Local Server answers (LAN up). Without it no payment can be authorized.
  final bool reachable;

  /// online · offline (no cloud contact: offline budgets) · locked (offline too long)
  final String mode;

  /// This device's approved payments that are not in the cloud yet.
  final int unsynced;
  final DateTime? lastCloudContact;
  final DateTime? checkedAt;

  bool get offline => !reachable || mode != 'online';
}

class PosState {
  PosState({this.phase = Phase.loading, this.catalog, Cart? cart, this.staff, this.link = const LinkStatus(), this.error}) : cart = cart ?? Cart();

  final Phase phase;
  final Catalog? catalog;
  final Cart cart;
  final StaffSession? staff;
  final LinkStatus link;
  final String? error;

  PosState copyWith({
    Phase? phase,
    Catalog? catalog,
    Cart? cart,
    StaffSession? staff,
    bool clearStaff = false,
    LinkStatus? link,
    String? error,
    bool clearError = false,
  }) => PosState(
    phase: phase ?? this.phase,
    catalog: catalog ?? this.catalog,
    cart: cart ?? this.cart,
    staff: clearStaff ? null : (staff ?? this.staff),
    link: link ?? this.link,
    error: clearError ? null : (error ?? this.error),
  );
}

final posControllerProvider = NotifierProvider<PosController, PosState>(PosController.new);

/// The POS: one enrolled device, one signed-in cashier, one cart. All money decisions are made
/// by the Local Server; this controller never reports a payment as paid without its verified,
/// signed authorization (PosClient), and never pays in another way when it is unreachable.
class PosController extends Notifier<PosState> {
  static const _keyName = 'eventos_pos_device_key';

  PosClient? _client;
  Timer? _statusTimer;
  Timer? _lockTimer;

  PosEnvironment get env => ref.read(posEnvironmentProvider);
  PosClient get client => _client!;
  bool get enrolled => _client != null;

  /// The app can die with requests in flight (or the widget tree is replaced in tests): late
  /// answers are dropped instead of written into a disposed controller.
  @override
  set state(PosState value) {
    if (ref.mounted) super.state = value;
  }

  @override
  PosState build() {
    ref.onDispose(() {
      _statusTimer?.cancel();
      _lockTimer?.cancel();
      _client?.close();
      _client = null;
    });
    return PosState();
  }

  File get _cartFile => File('${env.dataDir.path}/cart.json');
  File get _catalogFile => File('${env.dataDir.path}/catalog.json');

  // --- Start-up and crash recovery -------------------------------------------------------------

  /// Opens the enrolled device (if any) and restores the state the app had before it stopped:
  /// the cart, the cached catalog, the signed-in cashier and any payment without an answer.
  Future<void> start() async {
    env.dataDir.createSync(recursive: true);
    if (!PosClient.isEnrolled(env.dbPath)) {
      state = state.copyWith(phase: Phase.setup);
      return;
    }
    final key = await env.vault.read(_keyName);
    if (key == null) {
      // The database survived but the keystore entry did not (app data restored to another
      // phone, keystore wiped): this device can no longer sign. It must be set up again.
      PosLog.info('device.key_missing');
      state = state.copyWith(phase: Phase.keyMissing);
      return;
    }
    _client = PosClient.open(env.dbPath, privateKeyPem: key);
    _restoreCart();
    _restoreCatalog();
    PosLog.info('app.started', {'device': client.deviceUuid});
    _startStatus();
    await refreshCatalog();
    _route();
  }

  void _route() {
    if (_client == null) return;
    if (client.pendingPayment != null) {
      state = state.copyWith(phase: Phase.recovery);
    } else if (client.staff == null) {
      state = state.copyWith(phase: Phase.login, clearStaff: true);
    } else if (state.phase == Phase.locked) {
      // stays locked
    } else {
      state = state.copyWith(phase: Phase.ready, staff: client.staff);
      _touch();
    }
  }

  void _restoreCart() {
    try {
      if (_cartFile.existsSync()) state = state.copyWith(cart: Cart.fromJson(jsonDecode(_cartFile.readAsStringSync()) as Map<String, dynamic>));
    } on Object {
      _cartFile.deleteSync();
    }
  }

  void _restoreCatalog() {
    try {
      if (_catalogFile.existsSync()) state = state.copyWith(catalog: Catalog.fromJson(jsonDecode(_catalogFile.readAsStringSync()) as Map<String, dynamic>));
    } on Object {
      _catalogFile.deleteSync();
    }
  }

  // --- Setup -----------------------------------------------------------------------------------

  /// Registers this device at the cloud (manager, online) and enrolls it at the Local Server.
  /// The private key goes to the platform keystore; the manager's token is revoked.
  Future<void> enroll({
    required CloudSetupApi cloud,
    required String organization,
    required String event,
    required TerminalChoice terminal,
    required String name,
    required Uri localServer,
  }) async {
    final registration = await cloud.registerDevice(organization, event, terminal.id, name);
    for (final f in [File(env.dbPath), File('${env.dbPath}-wal'), File('${env.dbPath}-shm'), _cartFile, _catalogFile]) {
      if (f.existsSync()) f.deleteSync();
    }
    final client = await PosClient.enroll(
      dbPath: env.dbPath,
      server: localServer,
      code: registration.enrollmentCode,
      caPem: registration.caCertificate,
      name: name,
      keyInDatabase: false,
    );
    await env.vault.write(_keyName, client.privateKeyPem);
    await cloud.logout();
    _client = client;
    PosLog.info('device.enrolled', {'device': client.deviceUuid});
    _startStatus();
    await refreshCatalog();
    state = state.copyWith(phase: Phase.login, cart: Cart());
  }

  /// Forget this device (e.g. revoked, or the keystore was lost). Refused while a payment has
  /// no answer.
  Future<void> reset() async {
    if (_client?.pendingPayment != null) throw StateError('Er is nog een betaling zonder antwoord.');
    _statusTimer?.cancel();
    _client?.close();
    _client = null;
    await env.vault.delete(_keyName);
    for (final f in [File(env.dbPath), File('${env.dbPath}-wal'), File('${env.dbPath}-shm'), _cartFile, _catalogFile]) {
      if (f.existsSync()) f.deleteSync();
    }
    PosLog.info('device.reset');
    state = PosState(phase: Phase.setup);
  }

  // --- Catalog and status ----------------------------------------------------------------------

  Future<void> refreshCatalog() async {
    try {
      final json = await client.catalog();
      if (!ref.mounted) return;
      _catalogFile.writeAsStringSync(jsonEncode(json));
      state = state.copyWith(catalog: Catalog.fromJson(json), clearError: true);
    } on Object catch (e) {
      if (!ref.mounted) return;
      PosLog.info('catalog.unavailable', {'error': e.runtimeType});
      state = state.copyWith(link: _down());
    }
  }

  LinkStatus _down() => LinkStatus(
    reachable: false,
    mode: state.link.mode,
    unsynced: state.link.unsynced,
    lastCloudContact: state.link.lastCloudContact,
    checkedAt: DateTime.now(),
  );

  void _startStatus() {
    _statusTimer?.cancel();
    _statusTimer = Timer.periodic(env.statusEvery, (_) => refreshStatus());
    unawaited(refreshStatus());
  }

  Future<void> refreshStatus() async {
    if (_client == null) return;
    try {
      final s = await client.deviceState();
      if (!ref.mounted || _client == null) return;
      final wasDown = !state.link.reachable;
      state = state.copyWith(
        link: LinkStatus(
          reachable: true,
          mode: s['mode'] as String? ?? 'online',
          unsynced: s['unsynced'] as int? ?? 0,
          lastCloudContact: parseProtocolTime(s['last_cloud_contact']),
          checkedAt: DateTime.now(),
        ),
      );
      if (s['staff'] == null && client.staff != null) {
        // The Local Server ended the session (expired, signed out elsewhere).
        await client.signOut();
        _route();
      }
      if (wasDown || state.catalog == null) await refreshCatalog();
      unawaited(client.refreshSync().catchError((Object _) {}));
    } on Object {
      if (ref.mounted) state = state.copyWith(link: _down());
    }
  }

  // --- Staff -----------------------------------------------------------------------------------

  Future<List<Map<String, String>>> staffList() => client.staffList();

  Future<StaffSignInResult> signIn(String staff, String pin) async {
    final result = await client.signIn(staff, pin);
    PosLog.info(result.ok ? 'staff.signed_in' : 'staff.sign_in_failed', {'staff': staff, 'code': result.code});
    if (result.ok) {
      state = state.copyWith(phase: Phase.ready, staff: result.session, clearError: true);
      _touch();
      _route();
    }
    return result;
  }

  Future<void> signOut() async {
    await client.signOut();
    PosLog.info('staff.signed_out');
    state = state.copyWith(phase: Phase.login, clearStaff: true);
  }

  // --- Lock ------------------------------------------------------------------------------------

  /// Any touch keeps the POS unlocked for [PosEnvironment.lockAfter].
  void touch() => _touch();

  void _touch() {
    _lockTimer?.cancel();
    if (state.phase == Phase.ready) _lockTimer = Timer(env.lockAfter, lock);
  }

  void lock() {
    if (state.phase != Phase.ready) return;
    _lockTimer?.cancel();
    PosLog.info('app.locked');
    state = state.copyWith(phase: Phase.locked);
  }

  /// Unlocking re-checks the PIN at the Local Server (also offline).
  Future<StaffSignInResult> unlock(String pin) async {
    final staff = client.staff ?? state.staff;
    if (staff == null) {
      state = state.copyWith(phase: Phase.login);
      return StaffSignInResult(code: DeclineCode.staffNotSignedIn);
    }
    final result = await client.signIn(staff.staff, pin);
    if (result.ok) {
      PosLog.info('app.unlocked');
      state = state.copyWith(phase: Phase.ready, staff: result.session);
      _touch();
      _route();
    }
    return result;
  }

  // --- Cart ------------------------------------------------------------------------------------

  void add(String product, [int n = 1]) => _setCart(state.cart.add(product, n));
  void clearCart() => _setCart(Cart());

  void _setCart(Cart cart) {
    state = state.copyWith(cart: cart);
    // Persisted on every change: an app crash never loses the order being rung up.
    _cartFile.writeAsStringSync(jsonEncode(cart.toJson()));
    _touch();
  }

  // --- Payment ---------------------------------------------------------------------------------

  /// Quick check before contacting the Local Server: is this an EventOS wallet code at all?
  static bool looksLikeWalletQr(String code) => QrCode.parse(code.trim()) != null;

  Future<PaymentOutcome> pay(String qr) async {
    final catalog = state.catalog!;
    final cart = state.cart;
    final outcome = await client.pay(qr: qr.trim(), lines: cart.lines(catalog), amount: cart.total(catalog));
    PosLog.info('payment.${outcome.status.name}', {'tx': outcome.tx, 'code': outcome.code, 'replay': outcome.replay});
    _after(outcome);
    return outcome;
  }

  Future<PaymentOutcome?> retryPending() async {
    final outcomes = await client.retryPending();
    for (final o in outcomes) {
      PosLog.info('payment.retry.${o.status.name}', {'tx': o.tx, 'code': o.code});
      _after(o);
    }
    _route();
    return outcomes.lastOrNull;
  }

  Future<PaymentOutcome?> abandonPending() async {
    final outcomes = await client.abandonPending();
    for (final o in outcomes) {
      PosLog.info('payment.abandon.${o.status.name}', {'tx': o.tx, 'code': o.code});
      _after(o);
    }
    _route();
    return outcomes.lastOrNull;
  }

  void _after(PaymentOutcome outcome) {
    if (outcome.paid) clearCart();
    if (outcome.code == DeclineCode.staffNotSignedIn || outcome.code == DeclineCode.staffNotAllowed) {
      unawaited(client.signOut());
      state = state.copyWith(phase: Phase.login, clearStaff: true);
    }
    unawaited(refreshStatus());
  }

  List<PosTransaction> history() => client.history(limit: 300);
}
