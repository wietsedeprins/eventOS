import 'package:eventos_offline/eventos_offline.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:intl/intl.dart';
import 'package:material_ui/material_ui.dart';

import '../../core/catalog.dart';
import '../../core/pos_controller.dart';
import '../../core/theme.dart';
import '../../shared/widgets.dart';
import '../pay/payment_result.dart';

/// Transactiehistoriek of this device, from its local outbox (also offline), with the sync
/// status the Local Server reports: in the cloud, or still waiting.
class HistoryScreen extends ConsumerStatefulWidget {
  const HistoryScreen({super.key});

  @override
  ConsumerState<HistoryScreen> createState() => _HistoryScreenState();
}

class _HistoryScreenState extends ConsumerState<HistoryScreen> {
  late List<PosTransaction> _items = ref.read(posControllerProvider.notifier).history();
  final _time = DateFormat('dd/MM HH:mm:ss', 'nl');

  Future<void> _refresh() async {
    final pos = ref.read(posControllerProvider.notifier);
    try {
      await pos.client.refreshSync();
    } on Object {
      // Offline LAN: show what the device knows.
    }
    await pos.refreshStatus();
    if (mounted) setState(() => _items = pos.history());
  }

  @override
  void initState() {
    super.initState();
    _refresh();
  }

  @override
  Widget build(BuildContext context) {
    final catalog = ref.watch(posControllerProvider.select((s) => s.catalog));
    final approved = _items.where((t) => t.approved).toList();
    final total = approved.fold<int>(0, (s, t) => s + t.amount);
    return Scaffold(
      appBar: AppBar(
        title: const Text('Transactiehistoriek'),
        actions: [IconButton(onPressed: _refresh, icon: const Icon(Icons.refresh), tooltip: 'Vernieuwen')],
      ),
      body: Column(
        children: [
          const LinkBanner(),
          ListTile(
            title: Text('${approved.length} betaald', style: const TextStyle(fontSize: 20, fontWeight: FontWeight.w700)),
            subtitle: const Text('op dit toestel'),
            trailing: Text(money(total), style: const TextStyle(fontSize: 22, fontWeight: FontWeight.w700)),
          ),
          const Divider(height: 1),
          Expanded(
            child: RefreshIndicator(
              onRefresh: _refresh,
              child: _items.isEmpty
                  ? ListView(
                      children: const [
                        Padding(
                          padding: EdgeInsets.all(32),
                          child: Center(child: Text('Nog geen transacties')),
                        ),
                      ],
                    )
                  : ListView.separated(
                      itemCount: _items.length,
                      separatorBuilder: (_, _) => const Divider(height: 1),
                      itemBuilder: (context, i) {
                        final t = _items[i];
                        final (IconData icon, Color color, String label) = switch (t.status) {
                          'approved' => (Icons.check_circle, approvedColor, 'Betaald'),
                          'pending' => (Icons.help, warningColor, 'Geen antwoord'),
                          'abandoned' => (Icons.block, Colors.grey, 'Afgebroken'),
                          _ => (Icons.cancel, declinedColor, declineReason(t.code)),
                        };
                        final items = t.request.lines.map((l) => '${l.qty}× ${catalog?.byId(l.product)?.name ?? 'product'}').join(', ');
                        return ListTile(
                          key: Key('tx-${t.tx}'),
                          leading: Icon(icon, color: color, size: 32),
                          title: Text('${money(t.amount)} · $label'),
                          subtitle: Text('${_time.format(t.createdAt.toLocal())} · $items', maxLines: 2, overflow: TextOverflow.ellipsis),
                          trailing: t.approved ? _SyncChip(t.sync) : null,
                        );
                      },
                    ),
            ),
          ),
        ],
      ),
    );
  }
}

class _SyncChip extends StatelessWidget {
  const _SyncChip(this.sync);
  final String? sync;

  @override
  Widget build(BuildContext context) {
    final synced = sync == 'synced';
    return Chip(
      avatar: Icon(synced ? Icons.cloud_done : Icons.cloud_upload, size: 18, color: synced ? approvedColor : warningColor),
      label: Text(synced ? 'in de cloud' : (sync == null ? 'onbekend' : 'wacht op sync')),
    );
  }
}
