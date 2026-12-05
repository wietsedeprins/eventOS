import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:material_ui/material_ui.dart';

import '../core/pos_controller.dart';
import '../core/theme.dart';

/// Always visible: is this POS connected, is the Local Server offline (budgets), how many
/// payments of this device are not in the cloud yet.
class LinkBanner extends ConsumerWidget {
  const LinkBanner({super.key});

  @override
  Widget build(BuildContext context, WidgetRef ref) {
    final link = ref.watch(posControllerProvider.select((s) => s.link));
    final (Color color, IconData icon, String text) = switch (link) {
      LinkStatus(reachable: false) => (declinedColor, Icons.wifi_off, 'Geen verbinding met de Local Server — betalen kan nu niet'),
      LinkStatus(mode: 'locked') => (declinedColor, Icons.lock_clock, 'Te lang offline — betalingen geblokkeerd tot de cloud terug bereikbaar is'),
      LinkStatus(mode: 'offline') => (warningColor, Icons.cloud_off, 'Offline modus — betalen kan, binnen het offline budget'),
      _ => (approvedColor, Icons.cloud_done, 'Online'),
    };
    final sync = link.unsynced == 0 ? 'alles gesynchroniseerd' : '${link.unsynced} niet gesynchroniseerd';
    return Semantics(
      liveRegion: true,
      label: '$text, $sync',
      child: Container(
        key: const Key('link-banner'),
        width: double.infinity,
        color: color,
        padding: const EdgeInsets.symmetric(horizontal: 16, vertical: 8),
        child: Row(
          children: [
            Icon(icon, color: Colors.white),
            const SizedBox(width: 10),
            Expanded(
              child: Text(
                text,
                style: const TextStyle(color: Colors.white, fontWeight: FontWeight.w600, fontSize: 16),
              ),
            ),
            Icon(link.unsynced == 0 ? Icons.done_all : Icons.sync, color: Colors.white, size: 20),
            const SizedBox(width: 6),
            Text(
              sync,
              key: const Key('sync-status'),
              style: const TextStyle(color: Colors.white, fontSize: 14),
            ),
          ],
        ),
      ),
    );
  }
}

/// A numeric keypad with big keys; the PIN itself is never shown.
class PinPad extends StatefulWidget {
  const PinPad({super.key, required this.onComplete, this.length = 6, this.busy = false, this.error});

  final int length;
  final bool busy;
  final String? error;
  final Future<void> Function(String pin) onComplete;

  @override
  State<PinPad> createState() => _PinPadState();
}

class _PinPadState extends State<PinPad> {
  String _pin = '';

  Future<void> _press(String key) async {
    if (widget.busy) return;
    if (key == '⌫') {
      setState(() => _pin = _pin.isEmpty ? '' : _pin.substring(0, _pin.length - 1));
      return;
    }
    if (key == 'C') {
      setState(() => _pin = '');
      return;
    }
    if (_pin.length >= widget.length) return;
    setState(() => _pin += key);
    if (_pin.length == widget.length) {
      final pin = _pin;
      await widget.onComplete(pin);
      if (mounted) setState(() => _pin = '');
    }
  }

  @override
  Widget build(BuildContext context) {
    final scheme = Theme.of(context).colorScheme;
    return ConstrainedBox(
      constraints: const BoxConstraints(maxWidth: 380),
      child: Column(
        mainAxisSize: MainAxisSize.min,
        children: [
          Semantics(
            label: '${_pin.length} van ${widget.length} cijfers ingegeven',
            child: Row(
              mainAxisAlignment: MainAxisAlignment.center,
              children: [
                for (var i = 0; i < widget.length; i++)
                  Container(
                    margin: const EdgeInsets.all(8),
                    width: 20,
                    height: 20,
                    decoration: BoxDecoration(shape: BoxShape.circle, color: i < _pin.length ? scheme.primary : scheme.outlineVariant),
                  ),
              ],
            ),
          ),
          SizedBox(
            height: 32,
            child: widget.busy
                ? const Center(child: SizedBox(width: 22, height: 22, child: CircularProgressIndicator(strokeWidth: 3)))
                : Text(
                    widget.error ?? '',
                    key: const Key('pin-error'),
                    style: const TextStyle(color: declinedColor, fontSize: 16, fontWeight: FontWeight.w600),
                  ),
          ),
          GridView.count(
            crossAxisCount: 3,
            shrinkWrap: true,
            mainAxisSpacing: 10,
            crossAxisSpacing: 10,
            childAspectRatio: 1.5,
            physics: const NeverScrollableScrollPhysics(),
            children: [
              for (final k in ['1', '2', '3', '4', '5', '6', '7', '8', '9', 'C', '0', '⌫'])
                FilledButton.tonal(
                  key: Key('pin-$k'),
                  onPressed: widget.busy ? null : () => _press(k),
                  style: FilledButton.styleFrom(padding: EdgeInsets.zero),
                  child: k == '⌫'
                      ? const Icon(Icons.backspace_outlined, size: 28, semanticLabel: 'wissen')
                      : Text(k, style: const TextStyle(fontSize: 30, fontWeight: FontWeight.w600)),
                ),
            ],
          ),
        ],
      ),
    );
  }
}

/// Terminal identification: which event, point of sale, terminal and device this is.
class TerminalHeader extends ConsumerWidget {
  const TerminalHeader({super.key});

  @override
  Widget build(BuildContext context, WidgetRef ref) {
    final catalog = ref.watch(posControllerProvider.select((s) => s.catalog));
    if (catalog == null) return const SizedBox.shrink();
    return Text(
      '${catalog.pointOfSale} · ${catalog.terminal}',
      key: const Key('terminal-id'),
      style: Theme.of(context).textTheme.titleMedium?.copyWith(fontWeight: FontWeight.w700),
      overflow: TextOverflow.ellipsis,
    );
  }
}
