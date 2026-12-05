import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:material_ui/material_ui.dart';
import 'package:url_launcher/url_launcher.dart';

import '../../../l10n/generated/app_localizations.dart';
import '../application/experience_providers.dart';
import 'content_gate.dart';
import 'program_page.dart';

class ArtistPage extends ConsumerWidget {
  const ArtistPage({super.key, required this.artistId});

  final String artistId;

  static const _linkLabels = {
    'website': 'Website',
    'instagram': 'Instagram',
    'spotify': 'Spotify',
    'youtube': 'YouTube',
    'soundcloud': 'SoundCloud',
    'tiktok': 'TikTok',
  };

  @override
  Widget build(BuildContext context, WidgetRef ref) {
    final l10n = AppLocalizations.of(context);
    final result = ref.watch(contentProvider).value;
    final content = result?.content;
    final artist = content?.artist(artistId);
    if (content == null || artist == null) {
      return Scaffold(
        appBar: AppBar(),
        body: const Center(child: CircularProgressIndicator()),
      );
    }
    final locale = contentLocale(context);
    final bio = content.t(artist.bio, locale);
    final theme = Theme.of(context);
    return Scaffold(
      appBar: AppBar(title: Text(artist.name)),
      body: ListView(
        padding: const EdgeInsets.only(bottom: 32),
        children: [
          if (artist.imageUrl != null)
            AspectRatio(
              aspectRatio: 16 / 10,
              child: Image.network(
                artist.imageUrl!,
                fit: BoxFit.cover,
                semanticLabel: artist.name,
                // Offline the photo may be missing: the page still works.
                errorBuilder: (_, _, _) => ColoredBox(
                  color: theme.colorScheme.surfaceContainerHighest,
                  child: Icon(
                    Icons.music_note,
                    size: 64,
                    color: theme.colorScheme.onSurfaceVariant,
                  ),
                ),
              ),
            ),
          Padding(
            padding: const EdgeInsets.fromLTRB(16, 16, 16, 0),
            child: Column(
              crossAxisAlignment: CrossAxisAlignment.start,
              children: [
                Semantics(
                  header: true,
                  child: Text(
                    artist.name,
                    style: theme.textTheme.headlineSmall,
                  ),
                ),
                if (artist.genre != null || artist.country != null)
                  Text(
                    [
                      artist.genre,
                      artist.country,
                    ].whereType<String>().join(' · '),
                    style: theme.textTheme.bodyLarge,
                  ),
                if (bio.isNotEmpty) ...[
                  const SizedBox(height: 12),
                  SelectableText(bio, style: theme.textTheme.bodyLarge),
                ],
              ],
            ),
          ),
          const SizedBox(height: 16),
          _Header(l10n.performances),
          for (final p in content.performancesOf(artist.id))
            PerformanceTile(
              content: content,
              performance: p,
              now: DateTime.now(),
              showArtist: false,
            ),
          if (artist.links.isNotEmpty) ...[
            _Header(l10n.links),
            Padding(
              padding: const EdgeInsets.symmetric(horizontal: 16),
              child: Wrap(
                spacing: 8,
                runSpacing: 8,
                children: [
                  for (final e in artist.links.entries)
                    ActionChip(
                      avatar: const Icon(Icons.open_in_new, size: 18),
                      label: Text(_linkLabels[e.key] ?? e.key),
                      onPressed: () => launchUrl(
                        Uri.parse(e.value),
                        mode: LaunchMode.externalApplication,
                      ),
                    ),
                ],
              ),
            ),
          ],
        ],
      ),
    );
  }
}

class _Header extends StatelessWidget {
  const _Header(this.text);

  final String text;

  @override
  Widget build(BuildContext context) => Padding(
    padding: const EdgeInsets.fromLTRB(16, 16, 16, 8),
    child: Semantics(
      header: true,
      child: Text(text, style: Theme.of(context).textTheme.titleMedium),
    ),
  );
}
