import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:material_ui/material_ui.dart';

import '../../core/pos_controller.dart';
import '../../shared/widgets.dart';

/// Terminal identification and support info. No keys, tokens or amounts are shown.
class DeviceScreen extends ConsumerWidget {
  const DeviceScreen({super.key});

  @override
  Widget build(BuildContext context, WidgetRef ref) {
    final state = ref.watch(posControllerProvider);
    final pos = ref.read(posControllerProvider.notifier);
    final c = state.catalog;
    final link = state.link;
    String row(String? v) => v == null || v.isEmpty ? '—' : v;
    return Scaffold(
      appBar: AppBar(title: const Text('Toestel')),
      body: ListView(
        children: [
          const LinkBanner(),
          ListTile(
            title: const Text('Evenement'),
            subtitle: Text(row(c?.event), key: const Key('device-event')),
          ),
          ListTile(title: const Text('Verkooppunt'), subtitle: Text(row(c?.pointOfSale))),
          ListTile(title: const Text('Terminal'), subtitle: Text(row(c?.terminal))),
          ListTile(title: const Text('Toestel'), subtitle: Text('${row(c?.device)}\n${pos.enrolled ? pos.client.deviceUuid : ''}')),
          ListTile(title: const Text('Local Server'), subtitle: Text(pos.enrolled ? pos.client.serverUri.toString() : '—')),
          ListTile(
            title: const Text('Verbinding'),
            subtitle: Text(
              [
                link.reachable ? 'Local Server bereikbaar' : 'Local Server NIET bereikbaar',
                'modus: ${link.mode}',
                'niet gesynchroniseerd: ${link.unsynced}',
                if (link.lastCloudContact != null) 'laatste cloudcontact: ${link.lastCloudContact!.toLocal()}',
              ].join('\n'),
            ),
          ),
          const Divider(),
          Padding(
            padding: const EdgeInsets.all(16),
            child: OutlinedButton.icon(
              key: const Key('device-reset'),
              icon: const Icon(Icons.restart_alt),
              label: const Text('Toestel opnieuw instellen'),
              onPressed: () async {
                final ok = await showDialog<bool>(
                  context: context,
                  builder: (ctx) => AlertDialog(
                    title: const Text('Toestel opnieuw instellen?'),
                    content: const Text(
                      'De koppeling met deze terminal en de lokale historiek worden gewist. Betalingen die de Local Server al goedkeurde, blijven bewaard en worden gesynchroniseerd. Een beheerder moet het toestel opnieuw registreren.',
                    ),
                    actions: [
                      TextButton(onPressed: () => Navigator.pop(ctx, false), child: const Text('Annuleren')),
                      FilledButton(onPressed: () => Navigator.pop(ctx, true), child: const Text('Wissen')),
                    ],
                  ),
                );
                if (ok != true) return;
                try {
                  await pos.reset();
                } on StateError catch (e) {
                  if (context.mounted) ScaffoldMessenger.of(context).showSnackBar(SnackBar(content: Text(e.message)));
                }
              },
            ),
          ),
        ],
      ),
    );
  }
}

/// The device key is gone from the keystore: this device can no longer sign payments.
class KeyMissingScreen extends ConsumerWidget {
  const KeyMissingScreen({super.key});

  @override
  Widget build(BuildContext context, WidgetRef ref) => Scaffold(
    body: Center(
      child: Padding(
        padding: const EdgeInsets.all(32),
        child: Column(
          mainAxisSize: MainAxisSize.min,
          children: [
            const Icon(Icons.key_off, size: 72),
            const Text('Toestelsleutel ontbreekt', style: TextStyle(fontSize: 26, fontWeight: FontWeight.w800)),
            const SizedBox(height: 12),
            const Text(
              'De beveiligde opslag van dit toestel bevat de sleutel niet meer. Een beheerder moet het toestel opnieuw registreren (en het oude intrekken).',
              textAlign: TextAlign.center,
            ),
            const SizedBox(height: 24),
            FilledButton(onPressed: () => ref.read(posControllerProvider.notifier).reset(), child: const Text('Opnieuw instellen')),
          ],
        ),
      ),
    ),
  );
}
