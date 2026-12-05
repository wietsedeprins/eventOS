import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:go_router/go_router.dart';
import 'package:material_ui/material_ui.dart';
import 'package:url_launcher/url_launcher.dart';

import '../../../l10n/generated/app_localizations.dart';
import '../application/experience_providers.dart';
import '../domain/content.dart';
import 'content_gate.dart';

const _infoIcons = {
  'getting_there': Icons.directions,
  'parking': Icons.local_parking,
  'opening_hours': Icons.schedule,
  'tickets': Icons.confirmation_number_outlined,
  'accessibility': Icons.accessible,
  'facilities': Icons.wc,
  'food_drinks': Icons.restaurant,
  'safety': Icons.health_and_safety_outlined,
  'lost_found': Icons.search,
  'sustainability': Icons.eco_outlined,
  'house_rules': Icons.gavel,
};

/// Practical info, FAQ, contact and notification settings: all available offline.
class InfoHubPage extends ConsumerWidget {
  const InfoHubPage({super.key});

  @override
  Widget build(BuildContext context, WidgetRef ref) {
    final l10n = AppLocalizations.of(context);
    return ContentGate(
      title: l10n.tabInfo,
      builder: (context, content, _) {
        final locale = contentLocale(context);
        final theme = Theme.of(context);
        return ListView(
          physics: const AlwaysScrollableScrollPhysics(),
          padding: const EdgeInsets.only(bottom: 32),
          children: [
            if (content.contact.emergencyPhone != null)
              _EmergencyCard(phone: content.contact.emergencyPhone!),
            if (content.info.isNotEmpty) ...[
              _SectionHeader(l10n.practicalInfo),
              for (final page in content.info)
                ListTile(
                  leading: Icon(
                    _infoIcons[page.category] ?? Icons.info_outline,
                  ),
                  title: Text(content.t(page.title, locale)),
                  trailing: const Icon(Icons.chevron_right),
                  onTap: () => context.push('/info/${page.id}'),
                ),
            ],
            if ((content.description ?? '').isNotEmpty ||
                (content.visitorInfo ?? '').isNotEmpty ||
                (content.locationText ?? '').isNotEmpty) ...[
              _SectionHeader(l10n.aboutEvent),
              Padding(
                padding: const EdgeInsets.symmetric(horizontal: 16),
                child: Column(
                  crossAxisAlignment: CrossAxisAlignment.start,
                  children: [
                    if ((content.description ?? '').isNotEmpty)
                      Text(
                        content.description!,
                        style: theme.textTheme.bodyLarge,
                      ),
                    if ((content.visitorInfo ?? '').isNotEmpty) ...[
                      const SizedBox(height: 8),
                      Text(
                        content.visitorInfo!,
                        style: theme.textTheme.bodyLarge,
                      ),
                    ],
                    if ((content.locationText ?? '').isNotEmpty) ...[
                      const SizedBox(height: 12),
                      Text(l10n.location, style: theme.textTheme.titleSmall),
                      Text(
                        content.locationText!,
                        style: theme.textTheme.bodyLarge,
                      ),
                    ],
                  ],
                ),
              ),
            ],
            if (content.faq.isNotEmpty) ...[
              _SectionHeader(l10n.faq),
              for (final item in content.faq)
                ExpansionTile(
                  title: Text(content.t(item.question, locale)),
                  subtitle: item.category == null
                      ? null
                      : Text(content.t(item.category, locale)),
                  childrenPadding: const EdgeInsets.fromLTRB(16, 0, 16, 16),
                  expandedCrossAxisAlignment: CrossAxisAlignment.start,
                  children: [
                    SelectableText(
                      content.t(item.answer, locale),
                      style: theme.textTheme.bodyLarge,
                    ),
                  ],
                ),
            ],
            if (!content.contact.isEmpty) ...[
              _SectionHeader(l10n.contact),
              _ContactCard(contact: content.contact),
            ],
            _SectionHeader(l10n.notifications),
            const _NotificationSettings(),
          ],
        );
      },
    );
  }
}

class InfoDetailPage extends ConsumerWidget {
  const InfoDetailPage({super.key, required this.pageId});

  final String pageId;

  @override
  Widget build(BuildContext context, WidgetRef ref) {
    final content = ref.watch(contentProvider).value?.content;
    final page = content?.info.where((i) => i.id == pageId).firstOrNull;
    if (content == null || page == null) {
      return Scaffold(
        appBar: AppBar(),
        body: const Center(child: CircularProgressIndicator()),
      );
    }
    final locale = contentLocale(context);
    return Scaffold(
      appBar: AppBar(title: Text(content.t(page.title, locale))),
      body: ListView(
        padding: const EdgeInsets.all(16),
        children: [
          SelectableText(
            content.t(page.body, locale),
            style: Theme.of(context).textTheme.bodyLarge,
          ),
        ],
      ),
    );
  }
}

class _SectionHeader extends StatelessWidget {
  const _SectionHeader(this.text);

  final String text;

  @override
  Widget build(BuildContext context) => Padding(
    padding: const EdgeInsets.fromLTRB(16, 24, 16, 8),
    child: Semantics(
      header: true,
      child: Text(
        text,
        style: Theme.of(context).textTheme.titleMedium
            ?.copyWith(fontWeight: FontWeight.w600),
      ),
    ),
  );
}

class _EmergencyCard extends StatelessWidget {
  const _EmergencyCard({required this.phone});

  final String phone;

  @override
  Widget build(BuildContext context) {
    final l10n = AppLocalizations.of(context);
    final scheme = Theme.of(context).colorScheme;
    return Card(
      margin: const EdgeInsets.fromLTRB(12, 12, 12, 0),
      color: scheme.errorContainer,
      child: ListTile(
        leading: Icon(Icons.emergency, color: scheme.onErrorContainer),
        title: Text(
          l10n.emergency,
          style: TextStyle(
            color: scheme.onErrorContainer,
            fontWeight: FontWeight.w600,
          ),
        ),
        subtitle: Text(phone, style: TextStyle(color: scheme.onErrorContainer)),
        trailing: Icon(
          Icons.call,
          color: scheme.onErrorContainer,
          semanticLabel: l10n.call,
        ),
        onTap: () =>
            launchUrl(Uri(scheme: 'tel', path: phone.replaceAll(' ', ''))),
      ),
    );
  }
}

class _ContactCard extends StatelessWidget {
  const _ContactCard({required this.contact});

  final Contact contact;

  @override
  Widget build(BuildContext context) {
    final l10n = AppLocalizations.of(context);
    return Column(
      children: [
        if (contact.phone != null)
          ListTile(
            leading: const Icon(Icons.call_outlined),
            title: Text(contact.phone!),
            subtitle: Text(l10n.call),
            onTap: () => launchUrl(
              Uri(scheme: 'tel', path: contact.phone!.replaceAll(' ', '')),
            ),
          ),
        if (contact.email != null)
          ListTile(
            leading: const Icon(Icons.mail_outline),
            title: Text(contact.email!),
            subtitle: Text(l10n.email),
            onTap: () => launchUrl(Uri(scheme: 'mailto', path: contact.email)),
          ),
        if (contact.website != null)
          ListTile(
            leading: const Icon(Icons.language),
            title: Text(Uri.parse(contact.website!).host),
            subtitle: Text(l10n.website),
            onTap: () => launchUrl(
              Uri.parse(contact.website!),
              mode: LaunchMode.externalApplication,
            ),
          ),
        if (contact.address != null || contact.hours != null)
          ListTile(
            leading: const Icon(Icons.place_outlined),
            title: Text(contact.address ?? l10n.openingHours),
            subtitle: contact.hours == null ? null : Text(contact.hours!),
          ),
        if (contact.socials.isNotEmpty)
          Padding(
            padding: const EdgeInsets.symmetric(horizontal: 16, vertical: 8),
            child: Wrap(
              spacing: 8,
              children: [
                for (final e in contact.socials.entries)
                  ActionChip(
                    label: Text(e.key[0].toUpperCase() + e.key.substring(1)),
                    onPressed: () => launchUrl(
                      Uri.parse(e.value),
                      mode: LaunchMode.externalApplication,
                    ),
                  ),
              ],
            ),
          ),
      ],
    );
  }
}

class _NotificationSettings extends ConsumerWidget {
  const _NotificationSettings();

  @override
  Widget build(BuildContext context, WidgetRef ref) {
    final l10n = AppLocalizations.of(context);
    final available = ref.watch(pushServiceProvider).available;
    final prefs = ref.watch(notificationPrefsProvider).value;
    if (!available) {
      return Padding(
        padding: const EdgeInsets.symmetric(horizontal: 16),
        child: Text(l10n.notificationsUnavailable),
      );
    }
    return Column(
      children: [
        SwitchListTile(
          title: Text(l10n.notifyNews),
          value: prefs?.news ?? true,
          onChanged: prefs == null
              ? null
              : (v) =>
                    ref.read(notificationPrefsProvider.notifier).set(news: v),
        ),
        SwitchListTile(
          title: Text(l10n.notifyProgram),
          value: prefs?.programChanges ?? true,
          onChanged: prefs == null
              ? null
              : (v) => ref
                    .read(notificationPrefsProvider.notifier)
                    .set(programChanges: v),
        ),
      ],
    );
  }
}
