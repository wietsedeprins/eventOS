import 'package:eventos_offline/eventos_offline.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:intl/intl.dart';
import 'package:material_ui/material_ui.dart';

import '../../core/catalog.dart';
import '../../core/feedback.dart';
import '../../core/pos_controller.dart';
import '../../core/theme.dart';
import '../../shared/widgets.dart';
import '../pay/payment_result.dart';

/// Herstel na app-crash: the app stopped while a payment had no answer. It is NOT paid until the
/// Local Server's signed authorization is here. Either the customer is still there (resend the
/// same request: the server is idempotent, never charged twice), or they left (only ask the
/// server what happened; nothing new is authorized).
class RecoveryScreen extends ConsumerStatefulWidget {
  const RecoveryScreen({super.key});

  @override
  ConsumerState<RecoveryScreen> createState() => _RecoveryScreenState();
}

class _RecoveryScreenState extends ConsumerState<RecoveryScreen> {
  bool _busy = false;
  PaymentOutcome? _last;

  Future<void> _do(Future<PaymentOutcome?> Function() action) async {
    setState(() => _busy = true);
    final outcome = await action();
    if (outcome != null) await ref.read(posEnvironmentProvider).feedback.play(outcome.paid ? FeedbackKind.approved : FeedbackKind.declined);
    if (mounted) {
      setState(() {
        _busy = false;
        _last = outcome;
      });
    }
  }

  @override
  Widget build(BuildContext context) {
    final pos = ref.read(posControllerProvider.notifier);
    final pending = pos.client.pendingPayment;
    return Scaffold(
      key: const Key('recovery-screen'),
      appBar: AppBar(title: const Text('Onderbroken betaling'), automaticallyImplyLeading: false),
      body: Column(
        children: [
          const LinkBanner(),
          Expanded(
            child: Center(
              child: SingleChildScrollView(
                padding: const EdgeInsets.all(24),
                child: ConstrainedBox(
                  constraints: const BoxConstraints(maxWidth: 520),
                  child: Column(
                    children: [
                      const Icon(Icons.restore, size: 72, color: warningColor),
                      const SizedBox(height: 8),
                      const Text(
                        'Een betaling kreeg geen antwoord',
                        style: TextStyle(fontSize: 26, fontWeight: FontWeight.w800),
                        textAlign: TextAlign.center,
                      ),
                      if (pending != null) ...[
                        const SizedBox(height: 12),
                        Text(
                          money(pending.amount),
                          key: const Key('recovery-amount'),
                          style: const TextStyle(fontSize: 40, fontWeight: FontWeight.w800),
                        ),
                        Text(DateFormat('dd/MM HH:mm:ss', 'nl').format(pending.createdAt.toLocal())),
                        const SizedBox(height: 12),
                        const Text(
                          'Deze betaling is NIET betaald zolang de Local Server ze niet bevestigt.',
                          textAlign: TextAlign.center,
                          style: TextStyle(fontSize: 18),
                        ),
                      ],
                      if (_last != null && _last!.status != PaymentStatus.approved)
                        Padding(
                          padding: const EdgeInsets.only(top: 12),
                          child: Text(
                            _last!.status == PaymentStatus.unknown ? 'Nog steeds geen antwoord — controleer de verbinding.' : declineReason(_last!.code),
                            key: const Key('recovery-result'),
                            style: const TextStyle(color: declinedColor, fontSize: 18),
                            textAlign: TextAlign.center,
                          ),
                        ),
                      const SizedBox(height: 24),
                      if (_busy) const CircularProgressIndicator(),
                      if (!_busy) ...[
                        FilledButton(
                          key: const Key('recovery-retry'),
                          style: FilledButton.styleFrom(minimumSize: const Size.fromHeight(72)),
                          onPressed: () => _do(pos.retryPending),
                          child: const Text('Klant is er nog: opnieuw versturen'),
                        ),
                        const SizedBox(height: 12),
                        OutlinedButton(
                          key: const Key('recovery-abandon'),
                          style: OutlinedButton.styleFrom(minimumSize: const Size.fromHeight(64)),
                          onPressed: () => _do(pos.abandonPending),
                          child: const Text('Klant is weg: afbreken'),
                        ),
                      ],
                    ],
                  ),
                ),
              ),
            ),
          ),
        ],
      ),
    );
  }
}
