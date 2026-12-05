import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:go_router/go_router.dart';
import 'package:intl/intl.dart';
import 'package:material_ui/material_ui.dart';

import '../../../l10n/generated/app_localizations.dart';
import '../application/experience_providers.dart';
import '../data/content_repository.dart';
import '../domain/content.dart';

/// Language of the visitor (app locale) for content texts.
String contentLocale(BuildContext context) =>
    Localizations.localeOf(context).languageCode;

/// Shows [builder] with the selected event's content; handles "no event chosen",
/// first load, load errors (only when there is no offline copy) and pull-to-refresh.
class ContentGate extends ConsumerWidget {
  const ContentGate({
    super.key,
    required this.title,
    required this.builder,
    this.actions = const [],
  });

  final String title;
  final List<Widget> actions;
  final Widget Function(
    BuildContext context,
    EventContent content,
    ContentResult result,
  )
  builder;

  @override
  Widget build(BuildContext context, WidgetRef ref) {
    final l10n = AppLocalizations.of(context);
    final eventId = ref.watch(experienceEventIdProvider);
    final content = ref.watch(contentProvider);
    final switchEvent = IconButton(
      tooltip: l10n.switchEvent,
      icon: const Icon(Icons.swap_horiz),
      onPressed: () => context.push('/events'),
    );

    Widget body;
    if (eventId == null) {
      body = const NoEventView();
    } else {
      body = content.when(
        loading: () => const Center(child: CircularProgressIndicator()),
        error: (_, _) =>
            _LoadError(onRetry: () => ref.invalidate(contentProvider)),
        data: (result) => result == null
            ? const NoEventView()
            : RefreshIndicator(
                onRefresh: () => ref.read(contentProvider.notifier).refresh(),
                child: Column(
                  children: [
                    if (result.fromCache)
                      OfflineNotice(syncedAt: result.syncedAt),
                    Expanded(child: builder(context, result.content, result)),
                  ],
                ),
              ),
      );
    }

    return Scaffold(
      appBar: AppBar(
        title: Text(
          content.value?.content.eventName ?? title,
          overflow: TextOverflow.ellipsis,
        ),
        actions: [...actions, switchEvent],
      ),
      body: body,
    );
  }
}

class OfflineNotice extends StatelessWidget {
  const OfflineNotice({super.key, this.syncedAt});

  final DateTime? syncedAt;

  @override
  Widget build(BuildContext context) {
    final l10n = AppLocalizations.of(context);
    final time = syncedAt == null
        ? ''
        : DateFormat.MMMd(contentLocale(context))
              .add_Hm()
              .format(syncedAt!.toLocal());
    final scheme = Theme.of(context).colorScheme;
    return Semantics(
      liveRegion: true,
      child: Container(
        width: double.infinity,
        color: scheme.secondaryContainer,
        padding: const EdgeInsets.symmetric(horizontal: 16, vertical: 8),
        child: Row(
          children: [
            Icon(Icons.cloud_off, size: 18, color: scheme.onSecondaryContainer),
            const SizedBox(width: 8),
            Expanded(
              child: Text(
                l10n.offlineSince(time),
                style: TextStyle(color: scheme.onSecondaryContainer),
              ),
            ),
          ],
        ),
      ),
    );
  }
}

class NoEventView extends StatelessWidget {
  const NoEventView({super.key});

  @override
  Widget build(BuildContext context) {
    final l10n = AppLocalizations.of(context);
    return Center(
      child: SingleChildScrollView(
        padding: const EdgeInsets.all(32),
        child: Column(
          mainAxisSize: MainAxisSize.min,
          children: [
            Icon(
              Icons.festival_outlined,
              size: 56,
              color: Theme.of(context).colorScheme.primary,
            ),
            const SizedBox(height: 16),
            Text(
              l10n.noEventTitle,
              style: Theme.of(context).textTheme.titleLarge,
              textAlign: TextAlign.center,
            ),
            const SizedBox(height: 8),
            Text(l10n.noEventBody, textAlign: TextAlign.center),
            const SizedBox(height: 24),
            FilledButton.icon(
              onPressed: () => context.push('/events'),
              icon: const Icon(Icons.search),
              label: Text(l10n.chooseEvent),
            ),
          ],
        ),
      ),
    );
  }
}

class _LoadError extends StatelessWidget {
  const _LoadError({required this.onRetry});

  final VoidCallback onRetry;

  @override
  Widget build(BuildContext context) {
    final l10n = AppLocalizations.of(context);
    return Center(
      child: Padding(
        padding: const EdgeInsets.all(24),
        child: Column(
          mainAxisSize: MainAxisSize.min,
          children: [
            Icon(
              Icons.wifi_off,
              size: 48,
              color: Theme.of(context).colorScheme.error,
            ),
            const SizedBox(height: 12),
            Text(l10n.loadError, textAlign: TextAlign.center),
            const SizedBox(height: 12),
            OutlinedButton.icon(
              onPressed: onRetry,
              icon: const Icon(Icons.refresh),
              label: Text(l10n.retry),
            ),
          ],
        ),
      ),
    );
  }
}

/// Heart button to mark a performance as favorite, with a spoken label.
class FavoriteButton extends ConsumerWidget {
  const FavoriteButton({
    super.key,
    required this.performanceId,
    required this.label,
  });

  final String performanceId;

  /// What is favorited, e.g. "De Nachtegalen, vrijdag 21:00".
  final String label;

  @override
  Widget build(BuildContext context, WidgetRef ref) {
    final l10n = AppLocalizations.of(context);
    final favorite =
        ref.watch(favoritesProvider).value?.contains(performanceId) ?? false;
    final text = favorite
        ? l10n.removeFavorite(label)
        : l10n.addFavorite(label);
    return IconButton(
      tooltip: text,
      isSelected: favorite,
      iconSize: 26,
      constraints: const BoxConstraints(minWidth: 48, minHeight: 48),
      icon: const Icon(Icons.favorite_border),
      selectedIcon: Icon(
        Icons.favorite,
        color: Theme.of(context).colorScheme.primary,
      ),
      onPressed: () =>
          ref.read(favoritesProvider.notifier).toggle(performanceId),
    );
  }
}

String formatDay(String day, String locale) {
  final label = DateFormat.MMMMEEEEd(locale).format(DateTime.parse(day));
  return label[0].toUpperCase() + label.substring(1);
}

String shortDay(String day, String locale) {
  final label = DateFormat.E(locale).format(DateTime.parse(day));
  return '${label[0].toUpperCase()}${label.substring(1)} ${DateTime.parse(day).day}';
}
