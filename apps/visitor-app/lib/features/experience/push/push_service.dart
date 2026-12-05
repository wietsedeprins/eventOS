import 'dart:async';
import 'dart:io' show Platform;

import 'package:firebase_core/firebase_core.dart';
import 'package:firebase_messaging/firebase_messaging.dart';

/// A push message received while the app is open, or a notification the visitor tapped.
class PushMessageEvent {
  const PushMessageEvent({
    this.title,
    this.body,
    this.data = const {},
    required this.opened,
  });

  final String? title;
  final String? body;
  final Map<String, String> data;

  /// True when the visitor tapped the notification (open the linked screen).
  final bool opened;
}

/// Platform push (FCM, which also delivers to iOS through APNs). Abstracted so the
/// app runs, and is tested, without Firebase.
abstract class PushService {
  bool get available;
  String get platform;

  /// Asks permission (first time) and returns the device token, or null when refused.
  Future<String?> token();
  Stream<String> get tokenRefresh;
  Stream<PushMessageEvent> get messages;
}

class NoPushService implements PushService {
  const NoPushService();

  @override
  bool get available => false;
  @override
  String get platform => 'android';
  @override
  Future<String?> token() async => null;
  @override
  Stream<String> get tokenRefresh => const Stream.empty();
  @override
  Stream<PushMessageEvent> get messages => const Stream.empty();
}

/// Firebase configuration from `--dart-define` (no google-services files in the repo):
///
/// ```
/// --dart-define=FIREBASE_PROJECT_ID=… --dart-define=FIREBASE_API_KEY=…
/// --dart-define=FIREBASE_APP_ID=… --dart-define=FIREBASE_SENDER_ID=…
/// ```
class FirebaseConfig {
  static const projectId = String.fromEnvironment('FIREBASE_PROJECT_ID');
  static const apiKey = String.fromEnvironment('FIREBASE_API_KEY');
  static const appId = String.fromEnvironment('FIREBASE_APP_ID');
  static const senderId = String.fromEnvironment('FIREBASE_SENDER_ID');

  static bool get configured =>
      projectId.isNotEmpty &&
      apiKey.isNotEmpty &&
      appId.isNotEmpty &&
      senderId.isNotEmpty;

  static FirebaseOptions get options => const FirebaseOptions(
    apiKey: apiKey,
    appId: appId,
    messagingSenderId: senderId,
    projectId: projectId,
  );
}

class FirebasePushService implements PushService {
  FirebasePushService._(this._messaging);

  final FirebaseMessaging _messaging;
  final _messages = StreamController<PushMessageEvent>.broadcast();

  /// Initialises Firebase when configured; otherwise the app runs without push.
  static Future<PushService> create() async {
    if (!FirebaseConfig.configured) return const NoPushService();
    try {
      await Firebase.initializeApp(options: FirebaseConfig.options);
      final service = FirebasePushService._(FirebaseMessaging.instance);
      service._listen();
      return service;
    } catch (_) {
      return const NoPushService();
    }
  }

  void _listen() {
    PushMessageEvent map(RemoteMessage m, bool opened) => PushMessageEvent(
      title: m.notification?.title,
      body: m.notification?.body,
      data: m.data.map((k, v) => MapEntry(k, '$v')),
      opened: opened,
    );
    FirebaseMessaging.onMessage.listen((m) => _messages.add(map(m, false)));
    FirebaseMessaging.onMessageOpenedApp.listen(
      (m) => _messages.add(map(m, true)),
    );
    _messaging.getInitialMessage().then((m) {
      if (m != null) _messages.add(map(m, true));
    });
  }

  @override
  bool get available => true;

  @override
  String get platform => Platform.isIOS ? 'ios' : 'android';

  @override
  Future<String?> token() async {
    final settings = await _messaging.requestPermission();
    if (settings.authorizationStatus == AuthorizationStatus.denied) return null;
    // The server sends with FCM HTTP v1 to registration tokens; the newer
    // register()/onRegistered (installation ids) is not used by the backend yet.
    // ignore: deprecated_member_use
    return _messaging.getToken();
  }

  @override
  // ignore: deprecated_member_use
  Stream<String> get tokenRefresh => _messaging.onTokenRefresh;

  @override
  Stream<PushMessageEvent> get messages => _messages.stream;
}
