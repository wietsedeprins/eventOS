import 'dart:async';

import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:go_router/go_router.dart';
import 'package:material_ui/material_ui.dart';

import '../../../l10n/generated/app_localizations.dart';
import '../application/experience_providers.dart';
import '../domain/content.dart';
import 'content_gate.dart';

/// Day schedule: a tab per festival day, filters for stage and favorites.
class ProgramPage extends ConsumerStatefulWidget {
  const ProgramPage({super.key, this.now});

  /// For tests.
  final DateTime Function()? now;

  @override
  ConsumerState<ProgramPage> createState() => _ProgramPageState();
}

class _ProgramPageState extends ConsumerState<ProgramPage> {
  String? _stage;
  bool _onlyFavorites = false;
  Timer? _tick;

  DateTime get _now => (widget.now ?? DateTime.now)();

  @override
  void initState() {
    super.initState();
    // Refresh "now playing" every minute.
    _tick = Timer.periodic(
      const Duration(minutes: 1),
      (_) => mounted ? setState(() {}) : null,
    );
  }

  @override
  void dispose() {
    _tick?.cancel();
    super.dispose();
  }

  @override
  Widget build(BuildContext context) {
    final l10n = AppLocalizations.of(context);
    return ContentGate(
      title: l10n.tabProgram,
      builder: (context, content, _) {
        final locale = contentLocale(context);
        final days = content.days;
        if (days.isEmpty) return _Empty(text: l10n.noPerformances);
        final favorites =
            ref.watch(favoritesProvider).value ?? const <String>{};
        final today = _currentDay(days);
        return DefaultTabController(
          length: days.length,
          initialIndex: days.indexOf(today).clamp(0, days.length - 1),
          child: Column(
            children: [
              Material(
                color: Theme.of(context).colorScheme.surface,
                child: TabBar(
                  isScrollable: days.length > 3,
                  tabs: [
                    for (final d in days)
                      Tab(
                        child: Text(
                          shortDay(d, locale),
                          semanticsLabel: formatDay(d, locale),
                        ),
                      ),
                  ],
                ),
              ),
              _Filters(
                stages: content.stages,
                stage: _stage,
                onlyFavorites: _onlyFavorites,
                locale: locale,
                content: content,
                onStage: (s) => setState(() => _stage = s),
                onFavorites: (v) => setState(() => _onlyFavorites = v),
              ),
              Expanded(
                child: TabBarView(
                  children: [
                    for (final d in days)
                      _DayList(
                        content: content,
                        performances: content.performances
                            .where((p) => p.day == d)
                            .where((p) => _stage == null || p.stageId == _stage)
                            .where(
                              (p) =>
                                  !_onlyFavorites || favorites.contains(p.id),
                            )
                            .toList(),
                        emptyText: _onlyFavorites
                            ? l10n.noFavorites
                            : l10n.noPerformances,
                        now: _now,
                      ),
                  ],
                ),
              ),
            ],
          ),
        );
      },
    );
  }

  /// Today's festival day (before 06:00 still the previous day), else the first day.
  String _currentDay(List<String> days) {
    final local = _now.subtract(const Duration(hours: 6));
    final key =
        '${local.year.toString().padLeft(4, '0')}-${local.month.toString().padLeft(2, '0')}-${local.day.toString().padLeft(2, '0')}';
    return days.contains(key) ? key : days.first;
  }
}

class _Filters extends StatelessWidget {
  const _Filters({
    required this.stages,
    required this.stage,
    required this.onlyFavorites,
    required this.locale,
    required this.content,
    required this.onStage,
    required this.onFavorites,
  });

  final List<Stage> stages;
  final String? stage;
  final bool onlyFavorites;
  final String locale;
  final EventContent content;
  final ValueChanged<String?> onStage;
  final ValueChanged<bool> onFavorites;

  @override
  Widget build(BuildContext context) {
    final l10n = AppLocalizations.of(context);
    return SingleChildScrollView(
      scrollDirection: Axis.horizontal,
      padding: const EdgeInsets.symmetric(horizontal: 12, vertical: 8),
      child: Row(
        children: [
          FilterChip(
            avatar: Icon(
              onlyFavorites ? Icons.favorite : Icons.favorite_border,
              size: 18,
            ),
            label: Text(l10n.onlyFavorites),
            selected: onlyFavorites,
            showCheckmark: false,
            onSelected: onFavorites,
          ),
          const SizedBox(width: 8),
          ChoiceChip(
            label: Text(l10n.allStages),
            selected: stage == null,
            onSelected: (_) => onStage(null),
          ),
          for (final s in stages) ...[
            const SizedBox(width: 8),
            ChoiceChip(
              avatar: CircleAvatar(
                backgroundColor: s.color ?? Colors.grey,
                radius: 6,
              ),
              label: Text(content.t(s.name, locale)),
              selected: stage == s.id,
              onSelected: (on) => onStage(on ? s.id : null),
            ),
          ],
        ],
      ),
    );
  }
}

class _DayList extends StatelessWidget {
  const _DayList({
    required this.content,
    required this.performances,
    required this.emptyText,
    required this.now,
  });

  final EventContent content;
  final List<Performance> performances;
  final String emptyText;
  final DateTime now;

  @override
  Widget build(BuildContext context) {
    if (performances.isEmpty) return _Empty(text: emptyText);
    return ListView.separated(
      physics: const AlwaysScrollableScrollPhysics(),
      padding: const EdgeInsets.only(bottom: 24),
      itemCount: performances.length,
      separatorBuilder: (_, _) => const Divider(height: 1),
      itemBuilder: (context, i) => PerformanceTile(
        content: content,
        performance: performances[i],
        now: now,
      ),
    );
  }
}

/// One performance: time, artist, stage, status and a favorite button.
class PerformanceTile extends StatelessWidget {
  const PerformanceTile({
    super.key,
    required this.content,
    required this.performance,
    required this.now,
    this.showArtist = true,
  });

  final EventContent content;
  final Performance performance;
  final DateTime now;
  final bool showArtist;

  @override
  Widget build(BuildContext context) {
    final l10n = AppLocalizations.of(context);
    final locale = contentLocale(context);
    final theme = Theme.of(context);
    final p = performance;
    final artist = content.artist(p.artistId);
    final stage = content.stage(p.stageId);
    final stageName = content.t(stage?.name, locale);
    final subtitle = content.t(p.title, locale);
    final playing = p.isPlayingAt(now);
    final name = showArtist ? (artist?.name ?? '') : formatDay(p.day, locale);

    // The favorite button stays outside the merged node, so screen readers
    // offer it as its own action next to "open artist".
    return Row(
      children: [
        Expanded(
          child: MergeSemantics(
            child: InkWell(
              onTap: artist == null
                  ? null
                  : () => context.push('/artists/${artist.id}'),
              child: Padding(
                padding: const EdgeInsets.fromLTRB(16, 10, 0, 10),
                child: Row(
                  children: [
                    SizedBox(
                      width: 64,
                      child: Column(
                        crossAxisAlignment: CrossAxisAlignment.start,
                        children: [
                          Text(
                            p.startTime,
                            style: theme.textTheme.titleMedium?.copyWith(
                              fontFeatures: const [
                                FontFeature.tabularFigures(),
                              ],
                            ),
                          ),
                          Text(p.endTime, style: theme.textTheme.bodySmall),
                        ],
                      ),
                    ),
                    Container(
                      width: 4,
                      height: 40,
                      margin: const EdgeInsets.only(right: 12),
                      decoration: BoxDecoration(
                        color: stage?.color ?? theme.colorScheme.outline,
                        borderRadius: BorderRadius.circular(2),
                      ),
                    ),
                    Expanded(
                      child: Semantics(
                        label: l10n.performanceSemantics(
                          name,
                          stageName,
                          p.startTime,
                          p.endTime,
                        ),
                        excludeSemantics: false,
                        child: Column(
                          crossAxisAlignment: CrossAxisAlignment.start,
                          children: [
                            Text(
                              name,
                              style: theme.textTheme.titleMedium?.copyWith(
                                decoration: p.cancelled
                                    ? TextDecoration.lineThrough
                                    : null,
                              ),
                            ),
                            Text(
                              [
                                stageName,
                                if (subtitle.isNotEmpty) subtitle,
                              ].join(' · '),
                              style: theme.textTheme.bodyMedium,
                            ),
                            if (playing || p.cancelled || p.changedAt != null)
                              Padding(
                                padding: const EdgeInsets.only(top: 4),
                                child: _StatusBadge(
                                  text: p.cancelled
                                      ? l10n.cancelled
                                      : playing
                                      ? l10n.nowPlaying
                                      : l10n.changed,
                                  color: p.cancelled
                                      ? theme.colorScheme.error
                                      : playing
                                      ? theme.colorScheme.primary
                                      : theme.colorScheme.tertiary,
                                ),
                              ),
                          ],
                        ),
                      ),
                    ),
                  ],
                ),
              ),
            ),
          ),
        ),
        Padding(
          padding: const EdgeInsets.only(right: 4),
          child: FavoriteButton(
            performanceId: p.id,
            label: '${artist?.name ?? ''} ${p.startTime}',
          ),
        ),
      ],
    );
  }
}

class _StatusBadge extends StatelessWidget {
  const _StatusBadge({required this.text, required this.color});

  final String text;
  final Color color;

  @override
  Widget build(BuildContext context) => Container(
    padding: const EdgeInsets.symmetric(horizontal: 8, vertical: 2),
    decoration: BoxDecoration(
      color: color,
      borderRadius: BorderRadius.circular(12),
    ),
    child: Text(
      text,
      style: Theme.of(context).textTheme.labelMedium?.copyWith(
        color: ThemeData.estimateBrightnessForColor(color) == Brightness.dark
            ? Colors.white
            : Colors.black,
      ),
    ),
  );
}

class _Empty extends StatelessWidget {
  const _Empty({required this.text});

  final String text;

  @override
  Widget build(BuildContext context) => ListView(
    physics: const AlwaysScrollableScrollPhysics(),
    padding: const EdgeInsets.all(32),
    children: [Text(text, textAlign: TextAlign.center)],
  );
}
