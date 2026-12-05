import 'dart:math';

import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:material_ui/material_ui.dart';
import 'package:url_launcher/url_launcher.dart';

import '../../../core/api/api_exception.dart';
import '../../../core/format/money.dart';
import '../../../shared/widgets/common.dart';
import '../application/wallet_providers.dart';
import '../domain/wallet.dart';

/// Online top-up: the server creates a payment at the payment provider, the
/// visitor pays on the provider's page (no card data in the app), and the
/// balance changes only once the provider confirms the payment to the server.
class TopupPage extends ConsumerStatefulWidget {
  const TopupPage({super.key, required this.walletId, this.currency = 'EUR'});

  final String walletId;
  final String currency;

  static const minAmount = 500;
  static const maxAmount = 25000;
  static const presets = [1000, 2000, 5000, 10000];

  @override
  ConsumerState<TopupPage> createState() => _TopupPageState();
}

class _TopupPageState extends ConsumerState<TopupPage> {
  int _amount = 2000;
  bool _busy = false;
  PreparedTopup? _prepared;

  /// One key per intent: a retry after a dropped connection reuses it.
  String _idempotencyKey = _newKey();

  static String _newKey() {
    final random = Random.secure();
    return 'app-${List.generate(24, (_) => random.nextInt(36).toRadixString(36)).join()}';
  }

  Future<void> _prepare() async {
    setState(() => _busy = true);
    try {
      final topup = await ref
          .read(walletRepositoryProvider)
          .prepareTopup(
            widget.walletId,
            amount: _amount,
            idempotencyKey: _idempotencyKey,
          );
      setState(() => _prepared = topup);
      await _pay(topup);
    } on ApiException catch (e) {
      if (mounted) {
        showMessage(
          context,
          e.isNetworkError
              ? 'Opwaarderen kan alleen met internet.'
              : (e.fieldErrors.values.firstOrNull ?? e.message),
        );
      }
    } finally {
      if (mounted) setState(() => _busy = false);
    }
  }

  Future<void> _pay(PreparedTopup topup) async {
    final url = topup.checkoutUrl;
    if (url == null) return;
    final ok = await launchUrl(
      Uri.parse(url),
      mode: LaunchMode.externalApplication,
    );
    if (!ok && mounted) {
      showMessage(context, 'De betaalpagina kon niet geopend worden.');
    }
  }

  Future<void> _refresh() async {
    final prepared = _prepared;
    if (prepared == null) return;
    setState(() => _busy = true);
    try {
      final topup = await ref
          .read(walletRepositoryProvider)
          .topupStatus(widget.walletId, prepared.id);
      setState(() => _prepared = topup);
      if (topup.succeeded) ref.invalidate(currentWalletProvider);
    } on ApiException catch (e) {
      if (mounted) showMessage(context, e.message);
    } finally {
      if (mounted) setState(() => _busy = false);
    }
  }

  @override
  Widget build(BuildContext context) {
    final prepared = _prepared;
    return Scaffold(
      appBar: AppBar(title: const Text('Opwaarderen')),
      body: ListView(
        padding: const EdgeInsets.all(16),
        children: [
          if (prepared == null) ...[
            const Text('Kies een bedrag'),
            const SizedBox(height: 12),
            Wrap(
              spacing: 8,
              runSpacing: 8,
              children: [
                for (final p in TopupPage.presets)
                  ChoiceChip(
                    label: Text(formatMoney(p, widget.currency)),
                    selected: _amount == p,
                    onSelected: (_) => setState(() {
                      _amount = p;
                      _idempotencyKey = _newKey();
                    }),
                  ),
              ],
            ),
            const SizedBox(height: 16),
            Text(
              'Bedrag: ${formatMoney(_amount, widget.currency)}',
              style: Theme.of(context).textTheme.titleMedium,
            ),
            Slider(
              value: _amount.toDouble(),
              min: TopupPage.minAmount.toDouble(),
              max: TopupPage.maxAmount.toDouble(),
              divisions: (TopupPage.maxAmount - TopupPage.minAmount) ~/ 500,
              label: formatMoney(_amount, widget.currency),
              onChanged: (v) => setState(() {
                _amount = v.round();
                _idempotencyKey = _newKey();
              }),
            ),
            Text(
              'Minimum ${formatMoney(TopupPage.minAmount, widget.currency)}, maximum ${formatMoney(TopupPage.maxAmount, widget.currency)}.',
            ),
            const SizedBox(height: 24),
            FilledButton(
              onPressed: _busy ? null : _prepare,
              child: const Text('Verder'),
            ),
          ] else ...[
            Icon(
              prepared.succeeded
                  ? Icons.check_circle
                  : prepared.isOpen
                  ? Icons.hourglass_top
                  : Icons.error_outline,
              size: 56,
            ),
            const SizedBox(height: 12),
            Text(
              switch (prepared.status) {
                'succeeded' =>
                  '${formatMoney(prepared.amount, prepared.currency)} staat op je wallet',
                'failed' => 'De betaling is mislukt',
                'cancelled' => 'De betaling werd geannuleerd',
                'expired' => 'De betaling is verlopen',
                _ =>
                  'Betaal ${formatMoney(prepared.amount, prepared.currency)} bij de betaalprovider',
              },
              textAlign: TextAlign.center,
              style: Theme.of(context).textTheme.titleMedium,
            ),
            const SizedBox(height: 8),
            Text(
              prepared.isOpen
                  ? 'Je saldo verandert pas wanneer de betaling bevestigd is. Kom na het betalen terug naar de app.'
                  : prepared.succeeded
                  ? 'Je saldo is bijgewerkt.'
                  : 'Er werd niets aangerekend op je wallet. Probeer het opnieuw.',
              textAlign: TextAlign.center,
            ),
            const SizedBox(height: 24),
            if (prepared.isOpen && prepared.checkoutUrl != null)
              FilledButton(
                onPressed: _busy ? null : () => _pay(prepared),
                child: const Text('Naar de betaalpagina'),
              ),
            if (prepared.isOpen) ...[
              const SizedBox(height: 8),
              OutlinedButton(
                onPressed: _busy ? null : _refresh,
                child: const Text('Status controleren'),
              ),
            ],
            if (!prepared.isOpen && !prepared.succeeded)
              FilledButton(
                onPressed: () => setState(() {
                  _prepared = null;
                  _idempotencyKey = _newKey();
                }),
                child: const Text('Opnieuw proberen'),
              ),
            const SizedBox(height: 8),
            TextButton(
              onPressed: () => Navigator.of(context).maybePop(),
              child: const Text('Terug naar wallet'),
            ),
          ],
        ],
      ),
    );
  }
}
