import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:go_router/go_router.dart';
import 'package:intl/intl.dart';
import 'package:material_ui/material_ui.dart';

import '../../../l10n/generated/app_localizations.dart';
import '../application/experience_providers.dart';
import 'content_gate.dart';

class NewsPage extends ConsumerWidget {
  const NewsPage({super.key});

  @override
  Widget build(BuildContext context, WidgetRef ref) {
    final l10n = AppLocalizations.of(context);
    return ContentGate(
      title: l10n.tabNews,
      builder: (context, content, _) {
        final locale = contentLocale(context);
        if (content.news.isEmpty) {
          return ListView(
            physics: const AlwaysScrollableScrollPhysics(),
            padding: const EdgeInsets.all(32),
            children: [Text(l10n.noNews, textAlign: TextAlign.center)],
          );
        }
        final date = DateFormat.MMMd(locale).add_Hm();
        return ListView.builder(
          physics: const AlwaysScrollableScrollPhysics(),
          padding: const EdgeInsets.all(12),
          itemCount: content.news.length,
          itemBuilder: (context, i) {
            final post = content.news[i];
            return Card(
              child: InkWell(
                borderRadius: BorderRadius.circular(12),
                onTap: () => context.push('/news/${post.id}'),
                child: Padding(
                  padding: const EdgeInsets.all(16),
                  child: Column(
                    crossAxisAlignment: CrossAxisAlignment.start,
                    children: [
                      Row(
                        children: [
                          if (post.pinned) ...[
                            Icon(
                              Icons.push_pin,
                              size: 16,
                              semanticLabel: l10n.pinned,
                              color: Theme.of(context).colorScheme.primary,
                            ),
                            const SizedBox(width: 4),
                          ],
                          Text(
                            date.format(post.publishedAt.toLocal()),
                            style: Theme.of(context).textTheme.bodySmall,
                          ),
                        ],
                      ),
                      const SizedBox(height: 4),
                      Text(
                        content.t(post.title, locale),
                        style: Theme.of(context).textTheme.titleMedium,
                      ),
                      const SizedBox(height: 4),
                      Text(
                        content.t(post.body, locale),
                        maxLines: 3,
                        overflow: TextOverflow.ellipsis,
                      ),
                    ],
                  ),
                ),
              ),
            );
          },
        );
      },
    );
  }
}

class NewsDetailPage extends ConsumerWidget {
  const NewsDetailPage({super.key, required this.newsId});

  final String newsId;

  @override
  Widget build(BuildContext context, WidgetRef ref) {
    final content = ref.watch(contentProvider).value?.content;
    final post = content?.news.where((n) => n.id == newsId).firstOrNull;
    if (content == null || post == null) {
      return Scaffold(
        appBar: AppBar(),
        body: const Center(child: CircularProgressIndicator()),
      );
    }
    final locale = contentLocale(context);
    final theme = Theme.of(context);
    return Scaffold(
      appBar: AppBar(title: Text(AppLocalizations.of(context).news)),
      body: ListView(
        padding: const EdgeInsets.all(16),
        children: [
          Text(
            DateFormat.yMMMMd(locale)
                .add_Hm()
                .format(post.publishedAt.toLocal()),
            style: theme.textTheme.bodySmall,
          ),
          const SizedBox(height: 8),
          Semantics(
            header: true,
            child: Text(
              content.t(post.title, locale),
              style: theme.textTheme.headlineSmall,
            ),
          ),
          const SizedBox(height: 12),
          SelectableText(
            content.t(post.body, locale),
            style: theme.textTheme.bodyLarge,
          ),
        ],
      ),
    );
  }
}
