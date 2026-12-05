import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:material_ui/material_ui.dart';

import '../../../core/format/money.dart';
import '../../../shared/widgets/common.dart';
import '../application/wallet_providers.dart';

class TransactionsPage extends ConsumerWidget {
  const TransactionsPage({super.key, required this.walletId});

  final String walletId;

  @override
  Widget build(BuildContext context, WidgetRef ref) {
    final result = ref.watch(walletTransactionsProvider(walletId));

    return Scaffold(
      appBar: AppBar(title: const Text('Transactiehistoriek')),
      body: RefreshIndicator(
        onRefresh: () =>
            ref.refresh(walletTransactionsProvider(walletId).future),
        child: result.when(
          loading: () => const LoadingView(),
          error: (e, _) => ListView(
            children: [
              ErrorView(
                error: e,
                onRetry: () =>
                    ref.invalidate(walletTransactionsProvider(walletId)),
              ),
            ],
          ),
          data: (data) => ListView(
            children: [
              if (data.fromCache)
                const ListTile(
                  leading: Icon(Icons.cloud_off),
                  title: Text('Offline: laatst bewaarde historiek.'),
                ),
              if (data.items.isEmpty)
                const Padding(
                  padding: EdgeInsets.all(32),
                  child: Text(
                    'Nog geen transacties.',
                    textAlign: TextAlign.center,
                  ),
                ),
              for (final t in data.items)
                ListTile(
                  leading: Icon(
                    t.availableChange >= 0
                        ? Icons.south_west
                        : Icons.north_east,
                  ),
                  title: Text(t.description ?? t.label),
                  subtitle: Text(
                    '${t.label} · ${formatDateTime(t.occurredAt)}',
                  ),
                  trailing: Column(
                    mainAxisAlignment: MainAxisAlignment.center,
                    crossAxisAlignment: CrossAxisAlignment.end,
                    children: [
                      Text(
                        formatMoney(
                          t.availableChange,
                          t.currency,
                          signed: true,
                        ),
                        style: const TextStyle(fontWeight: FontWeight.w600),
                      ),
                      if (t.reservedChange != 0)
                        Text(
                          'gereserveerd ${formatMoney(t.reservedChange, t.currency, signed: true)}',
                          style: Theme.of(context).textTheme.bodySmall,
                        ),
                    ],
                  ),
                ),
            ],
          ),
        ),
      ),
    );
  }
}
