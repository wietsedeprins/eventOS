import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:go_router/go_router.dart';
import 'package:material_ui/material_ui.dart';

import '../../../core/format/money.dart';
import '../../../shared/widgets/common.dart';
import '../../../shared/widgets/sync_status_banner.dart';
import '../../events/application/events_providers.dart';
import '../application/wallet_providers.dart';
import '../domain/wallet.dart';

/// Home screen: the wallet of the selected event.
class WalletPage extends ConsumerWidget {
  const WalletPage({super.key});

  @override
  Widget build(BuildContext context, WidgetRef ref) {
    final event = ref.watch(selectedEventProvider);
    final wallet = ref.watch(currentWalletProvider);

    return Scaffold(
      appBar: AppBar(title: Text(event.value?.name ?? 'Mijn wallet')),
      body: Column(
        children: [
          const SyncStatusBanner(),
          Expanded(
            child: RefreshIndicator(
              onRefresh: () => ref.refresh(currentWalletProvider.future),
              child: event.value == null && !event.isLoading
                  ? ListView(children: [_NoEventSelected()])
                  : wallet.when(
                      loading: () => const LoadingView(),
                      error: (e, _) => ListView(
                        children: [
                          ErrorView(
                            error: e,
                            onRetry: () =>
                                ref.invalidate(currentWalletProvider),
                          ),
                        ],
                      ),
                      data: (view) => view == null
                          ? ListView(children: [_NoEventSelected()])
                          : _WalletContent(view: view),
                    ),
            ),
          ),
        ],
      ),
    );
  }
}

class _NoEventSelected extends StatelessWidget {
  @override
  Widget build(BuildContext context) => Padding(
    padding: const EdgeInsets.all(32),
    child: Column(
      children: [
        const Icon(Icons.event_available, size: 64),
        const SizedBox(height: 12),
        const Text(
          'Kies een evenement om je wallet te openen.',
          textAlign: TextAlign.center,
        ),
        const SizedBox(height: 16),
        FilledButton(
          onPressed: () => context.go('/events'),
          child: const Text('Evenementen bekijken'),
        ),
      ],
    ),
  );
}

class _WalletContent extends StatelessWidget {
  const _WalletContent({required this.view});

  final WalletView view;

  @override
  Widget build(BuildContext context) {
    final wallet = view.wallet;
    return ListView(
      padding: const EdgeInsets.all(16),
      children: [
        BalanceCard(view: view),
        const SizedBox(height: 16),
        if (!wallet.isActive)
          Card(
            color: Theme.of(context).colorScheme.errorContainer,
            child: const ListTile(
              leading: Icon(Icons.block),
              title: Text(
                'Deze wallet is geblokkeerd. Neem contact op met de organisator.',
              ),
            ),
          ),
        GridView.count(
          crossAxisCount: 3,
          shrinkWrap: true,
          physics: const NeverScrollableScrollPhysics(),
          mainAxisSpacing: 12,
          crossAxisSpacing: 12,
          children: [
            _Action(
              icon: Icons.qr_code_2,
              label: 'Mijn QR-code',
              onTap: () => context.push('/wallet/${wallet.id}/qr'),
            ),
            _Action(
              icon: Icons.add_card,
              label: 'Opwaarderen',
              onTap: wallet.isActive
                  ? () => context.push('/wallet/${wallet.id}/topup')
                  : null,
            ),
            _Action(
              icon: Icons.receipt_long,
              label: 'Historiek',
              onTap: () => context.push('/wallet/${wallet.id}/transactions'),
            ),
          ],
        ),
        const SizedBox(height: 16),
        ListTile(
          contentPadding: EdgeInsets.zero,
          leading: const Icon(Icons.info_outline),
          title: const Text('Bezoekersinformatie'),
          trailing: const Icon(Icons.chevron_right),
          onTap: () => context.push('/events/${wallet.event.id}'),
        ),
      ],
    );
  }
}

class BalanceCard extends StatelessWidget {
  const BalanceCard({super.key, required this.view});

  final WalletView view;

  @override
  Widget build(BuildContext context) {
    final balance = view.balance;
    final brand = view.wallet.event.brand;
    final onBrand = brand.primary.computeLuminance() > 0.5
        ? Colors.black
        : Colors.white;
    final style = TextStyle(color: onBrand);

    return Card(
      color: brand.primary,
      child: Padding(
        padding: const EdgeInsets.all(20),
        child: Column(
          crossAxisAlignment: CrossAxisAlignment.start,
          children: [
            Text('Beschikbaar saldo', style: style),
            const SizedBox(height: 4),
            Text(
              balance == null
                  ? '—'
                  : formatMoney(balance.available, balance.currency),
              key: const Key('available-balance'),
              style: Theme.of(context).textTheme.displaySmall
                  ?.copyWith(color: onBrand, fontWeight: FontWeight.bold),
            ),
            const SizedBox(height: 12),
            if (balance != null)
              Row(
                children: [
                  Icon(Icons.lock_clock, size: 18, color: onBrand),
                  const SizedBox(width: 6),
                  Expanded(
                    child: Text(
                      'Gereserveerd voor offline betalen: ${formatMoney(balance.reservedOffline, balance.currency)}',
                      key: const Key('reserved-balance'),
                      style: style,
                    ),
                  ),
                ],
              ),
            if (balance == null)
              Text(
                'Saldo kon niet geverifieerd worden. Maak verbinding met internet.',
                style: style,
              ),
            const SizedBox(height: 8),
            Text(
              balance == null
                  ? ''
                  : view.fromCache
                  ? 'Laatst bekende saldo van ${formatDateTime(balance.issuedAt)}'
                  : 'Bijgewerkt ${formatDateTime(balance.issuedAt)}',
              style: style.copyWith(fontSize: 12),
            ),
          ],
        ),
      ),
    );
  }
}

class _Action extends StatelessWidget {
  const _Action({required this.icon, required this.label, this.onTap});

  final IconData icon;
  final String label;
  final VoidCallback? onTap;

  @override
  Widget build(BuildContext context) => Card(
    child: InkWell(
      onTap: onTap,
      borderRadius: BorderRadius.circular(12),
      child: Opacity(
        opacity: onTap == null ? 0.4 : 1,
        child: Column(
          mainAxisAlignment: MainAxisAlignment.center,
          children: [
            Icon(icon, size: 32),
            const SizedBox(height: 8),
            Text(label, textAlign: TextAlign.center),
          ],
        ),
      ),
    ),
  );
}
