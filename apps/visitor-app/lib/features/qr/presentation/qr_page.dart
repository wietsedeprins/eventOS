import 'dart:async';

import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:material_ui/material_ui.dart';
import 'package:qr_flutter/qr_flutter.dart';

import '../../../core/api/api_exception.dart';
import '../../../shared/widgets/common.dart';
import '../application/qr_controller.dart';
import '../domain/qr_code_generator.dart';
import '../domain/qr_credential.dart';

class QrPage extends ConsumerWidget {
  const QrPage({super.key, required this.walletId});

  final String walletId;

  @override
  Widget build(BuildContext context, WidgetRef ref) {
    final state = ref.watch(qrControllerProvider(walletId));
    final controller = ref.read(qrControllerProvider(walletId).notifier);

    Future<void> run(Future<void> Function() action, String done) async {
      try {
        await action();
        if (context.mounted) showMessage(context, done);
      } on ApiException catch (e) {
        if (context.mounted) {
          showMessage(
            context,
            e.isNetworkError
                ? 'Hiervoor is een internetverbinding nodig.'
                : e.message,
          );
        }
      }
    }

    return Scaffold(
      appBar: AppBar(title: const Text('Mijn QR-code')),
      body: state.when(
        loading: () => const LoadingView(),
        error: (e, _) => ErrorView(
          error: e,
          onRetry: () => ref.invalidate(qrControllerProvider(walletId)),
        ),
        data: (s) => ListView(
          padding: const EdgeInsets.all(24),
          children: [
            if (s.credential == null) ...[
              const Icon(Icons.qr_code_2, size: 96),
              const SizedBox(height: 12),
              const Text(
                'Met je persoonlijke QR-code betaal je aan de bar en kan je toegang krijgen. '
                'De code is gekoppeld aan dit toestel en verandert elke 30 seconden.',
                textAlign: TextAlign.center,
              ),
              const SizedBox(height: 24),
              FilledButton.icon(
                key: const Key('qr-issue'),
                onPressed: () => run(controller.issue, 'Je QR-code is klaar.'),
                icon: const Icon(Icons.add),
                label: const Text('QR-code aanmaken'),
              ),
            ] else ...[
              RotatingQrCode(credential: s.credential!),
              const SizedBox(height: 24),
              OutlinedButton.icon(
                onPressed: () async {
                  if (await _confirm(
                    context,
                    'QR-code vernieuwen?',
                    'Je huidige code werkt daarna niet meer.',
                  )) {
                    await run(controller.issue, 'Je QR-code is vernieuwd.');
                  }
                },
                icon: const Icon(Icons.autorenew),
                label: const Text('QR-code vernieuwen'),
              ),
              const SizedBox(height: 8),
              TextButton.icon(
                style: TextButton.styleFrom(
                  foregroundColor: Theme.of(context).colorScheme.error,
                ),
                onPressed: () async {
                  if (await _confirm(
                    context,
                    'QR-code blokkeren?',
                    'Gebruik dit als je denkt dat iemand anders je code heeft. Betalen met deze code is daarna niet meer mogelijk.',
                  )) {
                    await run(controller.block, 'Je QR-code is geblokkeerd.');
                  }
                },
                icon: const Icon(Icons.block),
                label: const Text('QR-code blokkeren'),
              ),
            ],
            const SizedBox(height: 24),
            const Text(
              'Telefoon verloren? Meld je aan op een ander toestel, open deze wallet en blokkeer of vernieuw je QR-code.',
              textAlign: TextAlign.center,
            ),
          ],
        ),
      ),
    );
  }

  static Future<bool> _confirm(
    BuildContext context,
    String title,
    String body,
  ) async =>
      await showDialog<bool>(
        context: context,
        builder: (context) => AlertDialog(
          title: Text(title),
          content: Text(body),
          actions: [
            TextButton(
              onPressed: () => Navigator.pop(context, false),
              child: const Text('Annuleren'),
            ),
            FilledButton(
              onPressed: () => Navigator.pop(context, true),
              child: const Text('Bevestigen'),
            ),
          ],
        ),
      ) ??
      false;
}

/// Shows the code for the current 30-second step and regenerates it locally (works offline).
class RotatingQrCode extends StatefulWidget {
  const RotatingQrCode({
    super.key,
    required this.credential,
    this.clock = DateTime.now,
  });

  final QrCredential credential;
  final DateTime Function() clock;

  @override
  State<RotatingQrCode> createState() => _RotatingQrCodeState();
}

class _RotatingQrCodeState extends State<RotatingQrCode> {
  static const _generator = QrCodeGenerator();
  Timer? _timer;
  String? _code;
  int _step = -1;
  int _remaining = QrCodeGenerator.stepSeconds;

  @override
  void initState() {
    super.initState();
    _tick();
    _timer = Timer.periodic(const Duration(seconds: 1), (_) => _tick());
  }

  @override
  void didUpdateWidget(RotatingQrCode oldWidget) {
    super.didUpdateWidget(oldWidget);
    if (oldWidget.credential.mediumId != widget.credential.mediumId) {
      _step = -1;
      _tick();
    }
  }

  Future<void> _tick() async {
    final now = widget.clock();
    final step = QrCodeGenerator.stepAt(now);
    final remaining = QrCodeGenerator.secondsRemaining(now);
    if (step != _step) {
      _step = step;
      final code = await _generator.generate(
        mediumId: widget.credential.mediumId,
        secret: widget.credential.secret,
        step: step,
      );
      if (mounted) setState(() => _code = code);
    }
    if (mounted && remaining != _remaining) {
      setState(() => _remaining = remaining);
    }
  }

  @override
  void dispose() {
    _timer?.cancel();
    super.dispose();
  }

  @override
  Widget build(BuildContext context) {
    final code = _code;
    return Column(
      children: [
        Container(
          padding: const EdgeInsets.all(16),
          decoration: BoxDecoration(
            color: Colors.white,
            borderRadius: BorderRadius.circular(16),
          ),
          child: code == null
              ? const SizedBox.square(dimension: 260, child: LoadingView())
              : Semantics(
                  label: 'Persoonlijke QR-code',
                  child: QrImageView(
                    data: code,
                    size: 260,
                    errorCorrectionLevel: QrErrorCorrectLevel.M,
                    backgroundColor: Colors.white,
                  ),
                ),
        ),
        const SizedBox(height: 12),
        LinearProgressIndicator(
          value: _remaining / QrCodeGenerator.stepSeconds,
        ),
        const SizedBox(height: 8),
        Text('Nieuwe code over $_remaining s', key: const Key('qr-countdown')),
      ],
    );
  }
}
