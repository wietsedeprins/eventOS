import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:material_ui/material_ui.dart';

import '../../core/pos_controller.dart';
import '../../shared/widgets.dart';
import '../staff/staff_login_screen.dart';

/// App-vergrendeling: after inactivity or when the app goes to the background. Unlocking needs
/// the kassa-PIN of the signed-in cashier (checked by the Local Server), or another cashier
/// signs in instead.
class LockScreen extends ConsumerStatefulWidget {
  const LockScreen({super.key});

  @override
  ConsumerState<LockScreen> createState() => _LockScreenState();
}

class _LockScreenState extends ConsumerState<LockScreen> {
  bool _busy = false;
  String? _error;

  Future<void> _unlock(String pin) async {
    setState(() {
      _busy = true;
      _error = null;
    });
    try {
      final r = await ref.read(posControllerProvider.notifier).unlock(pin);
      if (!r.ok && mounted) setState(() => _error = signInError(r));
    } on Object {
      if (mounted) setState(() => _error = 'Local Server niet bereikbaar');
    } finally {
      if (mounted) setState(() => _busy = false);
    }
  }

  @override
  Widget build(BuildContext context) {
    final staff = ref.watch(posControllerProvider.select((s) => s.staff));
    return PopScope(
      canPop: false,
      child: Scaffold(
        key: const Key('lock-screen'),
        appBar: AppBar(title: const TerminalHeader(), automaticallyImplyLeading: false),
        body: Column(
          children: [
            const LinkBanner(),
            Expanded(
              child: Center(
                child: SingleChildScrollView(
                  padding: const EdgeInsets.all(24),
                  child: Column(
                    children: [
                      const Icon(Icons.lock, size: 56),
                      Text('Vergrendeld', style: Theme.of(context).textTheme.headlineMedium),
                      Text(staff?.name ?? '', style: const TextStyle(fontSize: 18)),
                      const SizedBox(height: 12),
                      PinPad(onComplete: _unlock, busy: _busy, error: _error),
                      const SizedBox(height: 16),
                      TextButton.icon(
                        key: const Key('lock-switch-staff'),
                        onPressed: _busy ? null : () => ref.read(posControllerProvider.notifier).signOut(),
                        icon: const Icon(Icons.switch_account),
                        label: const Text('Andere medewerker'),
                      ),
                    ],
                  ),
                ),
              ),
            ),
          ],
        ),
      ),
    );
  }
}
