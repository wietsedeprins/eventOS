import 'dart:async';

import 'package:eventos_offline/eventos_offline.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:go_router/go_router.dart';
import 'package:material_ui/material_ui.dart';

import '../../core/catalog.dart';
import '../../core/feedback.dart';
import '../../core/pos_controller.dart';
import '../../shared/widgets.dart';
import 'payment_result.dart';

/// Afrekenen: scan the visitor's wallet QR, the Local Server authorizes (online or within the
/// offline budget), and the screen shows the result unmistakably, with sound.
class PayScreen extends ConsumerStatefulWidget {
  const PayScreen({super.key});

  @override
  ConsumerState<PayScreen> createState() => _PayScreenState();
}

class _PayScreenState extends ConsumerState<PayScreen> {
  bool _processing = false;
  PaymentOutcome? _outcome;
  int _amount = 0;
  String? _hint;
  Timer? _hold;

  PosController get _pos => ref.read(posControllerProvider.notifier);

  @override
  void initState() {
    super.initState();
    final s = ref.read(posControllerProvider);
    _amount = s.catalog == null ? 0 : s.cart.total(s.catalog!);
  }

  @override
  void dispose() {
    _hold?.cancel();
    super.dispose();
  }

  Future<void> _onCode(String code) async {
    if (_processing || _outcome != null) return;
    final env = ref.read(posEnvironmentProvider);
    if (!PosController.looksLikeWalletQr(code)) {
      unawaited(env.feedback.play(FeedbackKind.declined));
      setState(() => _hint = declineReason('not_a_wallet_qr'));
      return;
    }
    unawaited(env.feedback.play(FeedbackKind.scanned));
    setState(() {
      _processing = true;
      _hint = null;
    });
    final outcome = await _pos.pay(code);
    _show(outcome);
  }

  void _show(PaymentOutcome? outcome) {
    if (!mounted || outcome == null) return;
    final env = ref.read(posEnvironmentProvider);
    unawaited(env.feedback.play(outcome.paid ? FeedbackKind.approved : FeedbackKind.declined));
    setState(() {
      _processing = false;
      _outcome = outcome;
    });
    if (outcome.paid) _hold = Timer(env.resultHold, _next);
  }

  void _next() {
    if (mounted) context.go('/sell');
  }

  void _scanAgain() => setState(() {
    _outcome = null;
    _hint = null;
  });

  Future<void> _resolve(Future<PaymentOutcome?> Function() action) async {
    setState(() => _processing = true);
    final outcome = await action();
    if (!mounted) return;
    if (outcome == null) {
      setState(() => _processing = false);
      return;
    }
    _show(outcome);
  }

  @override
  Widget build(BuildContext context) {
    final env = ref.watch(posEnvironmentProvider);
    final outcome = _outcome;
    if (outcome != null) {
      return Scaffold(
        body: PaymentResultView(
          status: outcome.status,
          amount: _amount,
          code: outcome.code,
          children: switch (outcome.status) {
            PaymentStatus.approved => [FilledButton(key: const Key('next-sale'), style: onColour, onPressed: _next, child: const Text('Volgende klant'))],
            PaymentStatus.declined => [
              FilledButton(key: const Key('scan-again'), style: onColour, onPressed: _scanAgain, child: const Text('Opnieuw scannen')),
              const SizedBox(height: 12),
              OutlinedButton(key: const Key('back-to-cart'), style: onColourOutlined, onPressed: _next, child: const Text('Terug naar mandje')),
            ],
            PaymentStatus.unknown => [
              if (_processing) const CircularProgressIndicator(color: Colors.white),
              if (!_processing) ...[
                FilledButton(
                  key: const Key('pending-retry'),
                  style: onColour,
                  onPressed: () => _resolve(_pos.retryPending),
                  child: const Text('Opnieuw versturen\n(klant is er nog)', textAlign: TextAlign.center),
                ),
                const SizedBox(height: 12),
                OutlinedButton(
                  key: const Key('pending-abandon'),
                  style: onColourOutlined,
                  onPressed: () => _resolve(_pos.abandonPending),
                  child: const Text('Klant is weg: afbreken', textAlign: TextAlign.center),
                ),
              ],
            ],
          },
        ),
      );
    }

    return Scaffold(
      appBar: AppBar(
        title: const Text('Afrekenen'),
        leading: IconButton(icon: const Icon(Icons.close), tooltip: 'Annuleren', onPressed: _processing ? null : _next),
      ),
      body: Column(
        children: [
          const LinkBanner(),
          Container(
            width: double.infinity,
            padding: const EdgeInsets.symmetric(vertical: 16),
            color: Theme.of(context).colorScheme.primaryContainer,
            child: Column(
              children: [
                const Text('Te betalen', style: TextStyle(fontSize: 18)),
                Text(
                  money(_amount),
                  key: const Key('pay-amount'),
                  style: const TextStyle(fontSize: 44, fontWeight: FontWeight.w800),
                ),
              ],
            ),
          ),
          Expanded(
            child: Stack(
              fit: StackFit.expand,
              children: [
                env.scanner.build(context, _onCode),
                if (_processing)
                  const ColoredBox(
                    color: Colors.black54,
                    child: Center(
                      child: Column(
                        mainAxisSize: MainAxisSize.min,
                        children: [
                          CircularProgressIndicator(color: Colors.white),
                          SizedBox(height: 16),
                          Text(
                            'Betaling wordt gecontroleerd…',
                            key: Key('pay-processing'),
                            style: TextStyle(color: Colors.white, fontSize: 22),
                          ),
                        ],
                      ),
                    ),
                  ),
                Positioned(
                  left: 16,
                  right: 16,
                  bottom: 16,
                  child: Container(
                    padding: const EdgeInsets.all(12),
                    decoration: BoxDecoration(color: Colors.black87, borderRadius: BorderRadius.circular(12)),
                    child: Text(
                      _hint ?? 'Scan de QR-code in de EventOS-app van de bezoeker',
                      key: const Key('scan-hint'),
                      textAlign: TextAlign.center,
                      style: const TextStyle(color: Colors.white, fontSize: 18),
                    ),
                  ),
                ),
              ],
            ),
          ),
        ],
      ),
    );
  }
}
