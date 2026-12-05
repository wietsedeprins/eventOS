import 'dart:async';

import 'package:connectivity_plus/connectivity_plus.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:material_ui/material_ui.dart';

import '../../../core/router/app_router.dart';
import '../push/push_service.dart';
import 'experience_providers.dart';

/// Stream of connectivity changes; overridable in tests.
final connectivityChangesProvider = Provider<Stream<List<ConnectivityResult>>>(
  (ref) => Connectivity().onConnectivityChanged,
);

/// Keeps the offline content up to date: syncs when the app comes back to the
/// foreground, when the connection returns, every 10 minutes while open and when a
/// push message arrives. Opens the linked screen when a notification is tapped.
class ExperienceSync extends ConsumerStatefulWidget {
  const ExperienceSync({
    super.key,
    required this.child,
    required this.messengerKey,
  });

  final Widget child;
  final GlobalKey<ScaffoldMessengerState> messengerKey;

  @override
  ConsumerState<ExperienceSync> createState() => _ExperienceSyncState();
}

class _ExperienceSyncState extends ConsumerState<ExperienceSync> {
  late final AppLifecycleListener _lifecycle;
  StreamSubscription<List<ConnectivityResult>>? _connectivity;
  StreamSubscription<PushMessageEvent>? _messages;
  StreamSubscription<String>? _tokens;
  Timer? _timer;
  bool _wasOffline = false;

  @override
  void initState() {
    super.initState();
    _lifecycle = AppLifecycleListener(onResume: _sync);
    _connectivity = ref.read(connectivityChangesProvider).listen((results) {
      final offline = results.every((r) => r == ConnectivityResult.none);
      if (_wasOffline && !offline) _sync();
      _wasOffline = offline;
    });
    final push = ref.read(pushServiceProvider);
    _messages = push.messages.listen(_onMessage);
    _tokens = push.tokenRefresh.listen((_) {
      final eventId = ref.read(experienceEventIdProvider);
      if (eventId != null) {
        ref.read(pushSyncProvider).flush(eventId, force: true);
      }
    });
    _timer = Timer.periodic(const Duration(minutes: 10), (_) => _sync());
    // Switching events: stop notifications of the previous one, subscribe to the new one.
    ref.listenManual(experienceEventIdProvider, (previous, next) {
      if (previous != null && previous != next) {
        ref.read(pushRepositoryProvider).unfollow(previous).catchError((_) {});
      }
      if (next != null) ref.read(pushSyncProvider).flush(next, force: true);
    });
  }

  void _sync() {
    if (ref.read(experienceEventIdProvider) == null) return;
    ref.read(contentProvider.notifier).refresh();
  }

  void _onMessage(PushMessageEvent message) {
    _sync();
    final type = message.data['type'];
    final id = message.data['id'];
    final route = switch (type) {
      'news' when id != null => '/news/$id',
      'performance' => '/program',
      _ => '/news',
    };
    if (message.opened) {
      ref.read(routerProvider).push(route);
      return;
    }
    final title = message.title;
    if (title == null) return;
    widget.messengerKey.currentState?.showSnackBar(
      SnackBar(
        content: Text([title, message.body].whereType<String>().join('\n')),
        action: SnackBarAction(
          label: '›',
          onPressed: () => ref.read(routerProvider).push(route),
        ),
      ),
    );
  }

  @override
  void dispose() {
    _lifecycle.dispose();
    _connectivity?.cancel();
    _messages?.cancel();
    _tokens?.cancel();
    _timer?.cancel();
    super.dispose();
  }

  @override
  Widget build(BuildContext context) => widget.child;
}
