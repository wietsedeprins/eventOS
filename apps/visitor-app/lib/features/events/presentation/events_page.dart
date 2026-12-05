import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:go_router/go_router.dart';
import 'package:material_ui/material_ui.dart';

import '../../../core/format/money.dart';
import '../../../shared/widgets/common.dart';
import '../../../shared/widgets/sync_status_banner.dart';
import '../application/events_providers.dart';
import '../domain/event.dart';

class EventsPage extends ConsumerWidget {
  const EventsPage({super.key});

  @override
  Widget build(BuildContext context, WidgetRef ref) {
    final events = ref.watch(eventListProvider);
    final selected = ref.watch(selectedEventProvider).value;

    return Scaffold(
      appBar: AppBar(title: const Text('Evenementen')),
      body: Column(
        children: [
          const SyncStatusBanner(),
          Padding(
            padding: const EdgeInsets.fromLTRB(16, 12, 16, 4),
            child: SearchBar(
              hintText: 'Zoek op naam of stad',
              leading: const Icon(Icons.search),
              onSubmitted: (v) =>
                  ref.read(eventSearchProvider.notifier).set(v.trim()),
            ),
          ),
          Expanded(
            child: RefreshIndicator(
              onRefresh: () => ref.refresh(eventListProvider.future),
              child: events.when(
                loading: () => const LoadingView(),
                error: (e, _) => ListView(
                  children: [
                    ErrorView(
                      error: e,
                      onRetry: () => ref.invalidate(eventListProvider),
                    ),
                  ],
                ),
                data: (result) => result.value.isEmpty
                    ? ListView(
                        children: const [
                          Padding(
                            padding: EdgeInsets.all(32),
                            child: Text(
                              'Geen evenementen gevonden.',
                              textAlign: TextAlign.center,
                            ),
                          ),
                        ],
                      )
                    : ListView.separated(
                        padding: const EdgeInsets.all(16),
                        itemCount: result.value.length,
                        separatorBuilder: (_, _) => const SizedBox(height: 12),
                        itemBuilder: (context, i) => EventCard(
                          event: result.value[i],
                          selected: result.value[i].id == selected?.id,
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

class EventCard extends StatelessWidget {
  const EventCard({super.key, required this.event, this.selected = false});

  final EventInfo event;
  final bool selected;

  @override
  Widget build(BuildContext context) {
    final text = Theme.of(context).textTheme;
    return Card(
      clipBehavior: Clip.antiAlias,
      child: InkWell(
        onTap: () => context.push('/events/${event.id}'),
        child: Row(
          children: [
            Container(width: 8, height: 96, color: event.brand.primary),
            Expanded(
              child: Padding(
                padding: const EdgeInsets.all(12),
                child: Column(
                  crossAxisAlignment: CrossAxisAlignment.start,
                  children: [
                    Row(
                      children: [
                        Expanded(
                          child: Text(event.name, style: text.titleMedium),
                        ),
                        if (event.isLive)
                          const Chip(
                            label: Text('Nu bezig'),
                            visualDensity: VisualDensity.compact,
                          ),
                        if (selected)
                          const Icon(
                            Icons.check_circle,
                            semanticLabel: 'Geselecteerd',
                          ),
                      ],
                    ),
                    const SizedBox(height: 4),
                    Text(formatDate(event.startsAt), style: text.bodyMedium),
                    if (event.location.short.isNotEmpty)
                      Text(event.location.short, style: text.bodySmall),
                    Text(
                      event.organizerName,
                      style: text.bodySmall?.copyWith(
                        color: Theme.of(context).colorScheme.outline,
                      ),
                    ),
                  ],
                ),
              ),
            ),
          ],
        ),
      ),
    );
  }
}
