import 'package:eventos_offline/eventos_offline.dart';
import 'package:go_router/go_router.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:material_ui/material_ui.dart';

import '../../core/pos_controller.dart';
import '../../shared/widgets.dart';

String signInError(StaffSignInResult r) => switch (r.code) {
  DeclineCode.invalidPin => r.attemptsLeft != null ? 'Foute PIN — nog ${r.attemptsLeft} poging(en)' : 'Foute PIN',
  DeclineCode.pinLocked => 'Te veel foute pogingen — even geduld',
  DeclineCode.staffNotAllowed => 'Je hebt geen toegang tot dit verkooppunt',
  _ => r.message ?? 'Aanmelden mislukt (${r.code})',
};

/// Medewerkerslogin: pick your name (only staff with rights on this terminal are listed) and
/// type your kassa-PIN. The Local Server checks it, also without internet.
class StaffLoginScreen extends ConsumerStatefulWidget {
  const StaffLoginScreen({super.key});

  @override
  ConsumerState<StaffLoginScreen> createState() => _StaffLoginScreenState();
}

class _StaffLoginScreenState extends ConsumerState<StaffLoginScreen> {
  Future<List<Map<String, String>>>? _staff;
  Map<String, String>? _chosen;
  bool _busy = false;
  String? _error;

  @override
  void initState() {
    super.initState();
    _staff = ref.read(posControllerProvider.notifier).staffList();
  }

  void _load() => setState(() => _staff = ref.read(posControllerProvider.notifier).staffList());

  Future<void> _signIn(String pin) async {
    setState(() {
      _busy = true;
      _error = null;
    });
    try {
      final r = await ref.read(posControllerProvider.notifier).signIn(_chosen!['user']!, pin);
      if (!r.ok && mounted) setState(() => _error = signInError(r));
    } on Object {
      if (mounted) setState(() => _error = 'Local Server niet bereikbaar');
    } finally {
      if (mounted) setState(() => _busy = false);
    }
  }

  @override
  Widget build(BuildContext context) {
    return Scaffold(
      appBar: AppBar(
        title: const TerminalHeader(),
        leading: _chosen != null
            ? IconButton(icon: const Icon(Icons.arrow_back), tooltip: 'Andere medewerker', onPressed: () => setState(() => _chosen = null))
            : null,
        actions: [IconButton(icon: const Icon(Icons.info_outline), tooltip: 'Toestel', onPressed: () => context.push('/device'))],
      ),
      body: Column(
        children: [
          const LinkBanner(),
          Expanded(
            child: Center(
              child: _chosen == null
                  ? FutureBuilder(
                      future: _staff,
                      builder: (context, snap) {
                        if (snap.connectionState != ConnectionState.done) return const CircularProgressIndicator();
                        if (snap.hasError) {
                          return Column(
                            mainAxisSize: MainAxisSize.min,
                            children: [
                              const Text('Local Server niet bereikbaar', style: TextStyle(fontSize: 20)),
                              const SizedBox(height: 16),
                              FilledButton(onPressed: _load, child: const Text('Opnieuw')),
                            ],
                          );
                        }
                        final staff = snap.data!;
                        if (staff.isEmpty) {
                          return const Padding(
                            padding: EdgeInsets.all(24),
                            child: Text(
                              'Niemand heeft toegang tot deze terminal met een kassa-PIN.\nStel je kassa-PIN in via je EventOS-profiel.',
                              textAlign: TextAlign.center,
                            ),
                          );
                        }
                        return ConstrainedBox(
                          constraints: const BoxConstraints(maxWidth: 640),
                          child: ListView(
                            padding: const EdgeInsets.all(24),
                            shrinkWrap: true,
                            children: [
                              Text('Wie ben je?', style: Theme.of(context).textTheme.headlineMedium, textAlign: TextAlign.center),
                              const SizedBox(height: 16),
                              Wrap(
                                spacing: 12,
                                runSpacing: 12,
                                alignment: WrapAlignment.center,
                                children: [
                                  for (final s in staff)
                                    SizedBox(
                                      width: 280,
                                      child: FilledButton.tonalIcon(
                                        key: Key('staff-${s['user']}'),
                                        onPressed: () => setState(() {
                                          _chosen = s;
                                          _error = null;
                                        }),
                                        icon: const Icon(Icons.person, size: 28),
                                        label: Text(s['name']!, overflow: TextOverflow.ellipsis),
                                      ),
                                    ),
                                ],
                              ),
                            ],
                          ),
                        );
                      },
                    )
                  : SingleChildScrollView(
                      padding: const EdgeInsets.all(24),
                      child: Column(
                        children: [
                          Text(_chosen!['name']!, style: Theme.of(context).textTheme.headlineMedium),
                          const Text('Geef je kassa-PIN in'),
                          const SizedBox(height: 12),
                          PinPad(onComplete: _signIn, busy: _busy, error: _error),
                        ],
                      ),
                    ),
            ),
          ),
        ],
      ),
    );
  }
}
