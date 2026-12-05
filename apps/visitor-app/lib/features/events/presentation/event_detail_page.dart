import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:go_router/go_router.dart';
import 'package:material_ui/material_ui.dart';

import '../../../core/api/api_exception.dart';
import '../../../core/format/money.dart';
import '../../../shared/widgets/common.dart';
import '../../../shared/widgets/sync_status_banner.dart';
import '../../auth/application/auth_controller.dart';
import '../../wallet/application/wallet_providers.dart';
import '../application/events_providers.dart';
import '../domain/event.dart';

class EventDetailPage extends ConsumerStatefulWidget {
  const EventDetailPage({super.key, required this.eventId});

  final String eventId;

  @override
  ConsumerState<EventDetailPage> createState() => _EventDetailPageState();
}

class _EventDetailPageState extends ConsumerState<EventDetailPage> {
  bool _busy = false;

  Future<void> _select(EventInfo event) async {
    if (ref.read(authControllerProvider).value == null) {
      // Without an account: follow the event for program, news and info (no wallet).
      await ref.read(selectedEventProvider.notifier).select(event);
      if (mounted) context.go('/program');
      return;
    }
    setState(() => _busy = true);
    try {
      await selectEvent(ref, event);
      if (mounted) context.go('/');
    } on ApiException catch (e) {
      if (mounted) {
        showMessage(
          context,
          e.isNetworkError
              ? 'Een evenement kiezen kan alleen met internet.'
              : e.message,
        );
      }
    } finally {
      if (mounted) setState(() => _busy = false);
    }
  }

  @override
  Widget build(BuildContext context) {
    final detail = ref.watch(eventDetailProvider(widget.eventId));
    final selectedId = ref.watch(selectedEventProvider).value?.id;
    final signedIn = ref.watch(authControllerProvider).value != null;

    return detail.when(
      loading: () => Scaffold(appBar: AppBar(), body: const LoadingView()),
      error: (e, _) => Scaffold(
        appBar: AppBar(),
        body: ErrorView(
          error: e,
          onRetry: () => ref.invalidate(eventDetailProvider(widget.eventId)),
        ),
      ),
      data: (result) {
        final event = result.value;
        final text = Theme.of(context).textTheme;
        final onBrand = event.brand.primary.computeLuminance() > 0.5
            ? Colors.black
            : Colors.white;
        return Scaffold(
          appBar: AppBar(
            title: Text(event.name),
            backgroundColor: event.brand.primary,
            foregroundColor: onBrand,
          ),
          body: Column(
            children: [
              const SyncStatusBanner(),
              Expanded(
                child: ListView(
                  padding: const EdgeInsets.all(16),
                  children: [
                    Row(
                      children: [
                        if (event.brand.logoUrl != null && !result.fromCache)
                          Padding(
                            padding: const EdgeInsets.only(right: 12),
                            child: ClipRRect(
                              borderRadius: BorderRadius.circular(8),
                              child: Image.network(
                                event.brand.logoUrl!,
                                width: 48,
                                height: 48,
                                errorBuilder: (_, _, _) =>
                                    const SizedBox.shrink(),
                              ),
                            ),
                          ),
                        Expanded(
                          child: Text(
                            event.organizerName,
                            style: text.titleMedium,
                          ),
                        ),
                      ],
                    ),
                    const SizedBox(height: 16),
                    _InfoRow(
                      icon: Icons.schedule,
                      text:
                          '${formatDateTime(event.startsAt)}\ntot ${formatDateTime(event.endsAt)}',
                    ),
                    if (event.location.full.isNotEmpty)
                      _InfoRow(
                        icon: Icons.place_outlined,
                        text: event.location.full,
                      ),
                    if (event.description != null) ...[
                      const SizedBox(height: 16),
                      Text(event.description!),
                    ],
                    if (event.visitorInfo != null) ...[
                      const SizedBox(height: 24),
                      Text('Bezoekersinformatie', style: text.titleMedium),
                      const SizedBox(height: 8),
                      Card(
                        child: Padding(
                          padding: const EdgeInsets.all(16),
                          child: Text(event.visitorInfo!),
                        ),
                      ),
                    ],
                  ],
                ),
              ),
              SafeArea(
                child: Padding(
                  padding: const EdgeInsets.all(16),
                  child: SizedBox(
                    width: double.infinity,
                    child: selectedId == event.id
                        ? OutlinedButton.icon(
                            onPressed: () =>
                                context.go(signedIn ? '/' : '/program'),
                            icon: Icon(
                              signedIn
                                  ? Icons.account_balance_wallet
                                  : Icons.calendar_month,
                            ),
                            label: Text(
                              signedIn
                                  ? 'Naar mijn wallet'
                                  : 'Naar het programma',
                            ),
                          )
                        : FilledButton.icon(
                            key: const Key('select-event'),
                            style: FilledButton.styleFrom(
                              backgroundColor: event.brand.primary,
                              foregroundColor: onBrand,
                            ),
                            onPressed: _busy ? null : () => _select(event),
                            icon: const Icon(Icons.check),
                            label: const Text('Dit evenement kiezen'),
                          ),
                  ),
                ),
              ),
            ],
          ),
        );
      },
    );
  }
}

class _InfoRow extends StatelessWidget {
  const _InfoRow({required this.icon, required this.text});

  final IconData icon;
  final String text;

  @override
  Widget build(BuildContext context) => Padding(
    padding: const EdgeInsets.symmetric(vertical: 6),
    child: Row(
      crossAxisAlignment: CrossAxisAlignment.start,
      children: [
        Icon(icon, size: 20),
        const SizedBox(width: 12),
        Expanded(child: Text(text)),
      ],
    ),
  );
}
