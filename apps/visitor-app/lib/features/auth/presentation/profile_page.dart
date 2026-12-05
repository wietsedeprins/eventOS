import 'dart:convert';

import 'package:flutter/services.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:material_ui/material_ui.dart';

import '../../../core/api/api_exception.dart';
import '../../../core/format/money.dart';
import '../../../core/providers.dart';
import '../../../shared/widgets/common.dart';
import '../application/auth_controller.dart';
import '../domain/visitor.dart';

final _devicesProvider = FutureProvider.autoDispose<List<VisitorDeviceInfo>>(
  (ref) => ref.watch(authRepositoryProvider).devices(),
);

class ProfilePage extends ConsumerWidget {
  const ProfilePage({super.key});

  static const _languages = {
    'nl': 'Nederlands',
    'fr': 'Français',
    'en': 'English',
    'de': 'Deutsch',
  };

  @override
  Widget build(BuildContext context, WidgetRef ref) {
    final visitor = ref.watch(authControllerProvider).value;
    if (visitor == null) return const LoadingView();
    final devices = ref.watch(_devicesProvider);

    return Scaffold(
      appBar: AppBar(title: const Text('Profiel')),
      body: ListView(
        padding: const EdgeInsets.symmetric(vertical: 8),
        children: [
          ListTile(
            leading: CircleAvatar(
              child: Text(
                visitor.name.isNotEmpty ? visitor.name[0].toUpperCase() : '?',
              ),
            ),
            title: Text(visitor.name),
            subtitle: Text(visitor.email),
            trailing: IconButton(
              icon: const Icon(Icons.edit),
              tooltip: 'Naam wijzigen',
              onPressed: () => _editName(context, ref, visitor),
            ),
          ),
          ListTile(
            leading: const Icon(Icons.language),
            title: const Text('Taal'),
            trailing: DropdownButton<String>(
              value: _languages.containsKey(visitor.locale)
                  ? visitor.locale
                  : 'nl',
              onChanged: (v) => _run(
                context,
                () => ref
                    .read(authControllerProvider.notifier)
                    .updateProfile(locale: v),
              ),
              items: [
                for (final e in _languages.entries)
                  DropdownMenuItem(value: e.key, child: Text(e.value)),
              ],
            ),
          ),
          ListTile(
            leading: const Icon(Icons.password),
            title: const Text('Wachtwoord wijzigen'),
            onTap: () => showDialog<void>(
              context: context,
              builder: (_) => const _ChangePasswordDialog(),
            ),
          ),
          const Divider(),
          const Padding(
            padding: EdgeInsets.fromLTRB(16, 8, 16, 0),
            child: Text(
              'Aangemelde toestellen',
              style: TextStyle(fontWeight: FontWeight.w600),
            ),
          ),
          const Padding(
            padding: EdgeInsets.fromLTRB(16, 4, 16, 8),
            child: Text(
              'Telefoon kwijt? Meld hem hier af en blokkeer je QR-code in de wallet.',
            ),
          ),
          ...devices.when(
            loading: () => [
              const Padding(
                padding: EdgeInsets.all(16),
                child: LinearProgressIndicator(),
              ),
            ],
            error: (e, _) => [
              ListTile(
                leading: const Icon(Icons.cloud_off),
                title: Text(errorMessage(e)),
              ),
            ],
            data: (list) => [
              for (final d in list)
                ListTile(
                  leading: Icon(
                    d.platform == 'ios'
                        ? Icons.phone_iphone
                        : Icons.phone_android,
                  ),
                  title: Text(d.current ? '${d.name} (dit toestel)' : d.name),
                  subtitle: d.lastSeenAt != null
                      ? Text('Laatst actief: ${formatDateTime(d.lastSeenAt!)}')
                      : null,
                  trailing: d.current
                      ? null
                      : TextButton(
                          onPressed: () => _run(context, () async {
                            await ref
                                .read(authRepositoryProvider)
                                .revokeDevice(d.id);
                            ref.invalidate(_devicesProvider);
                          }),
                          child: const Text('Afmelden'),
                        ),
                ),
            ],
          ),
          const Divider(),
          const Padding(
            padding: EdgeInsets.fromLTRB(16, 8, 16, 0),
            child: Text(
              'Privacy',
              style: TextStyle(fontWeight: FontWeight.w600),
            ),
          ),
          ListTile(
            leading: const Icon(Icons.download),
            title: const Text('Mijn gegevens'),
            subtitle: const Text(
              'Alles wat we over je bewaren: profiel, toestellen, wallets en transacties.',
            ),
            onTap: () => Navigator.of(
              context,
            ).push(MaterialPageRoute<void>(builder: (_) => const MyDataPage())),
          ),
          ListTile(
            leading: const Icon(Icons.delete_forever),
            title: const Text('Account verwijderen'),
            subtitle: const Text(
              'Je naam en e-mailadres worden gewist. Heb je nog saldo? Vraag dan eerst een terugbetaling aan.',
            ),
            onTap: () => showDialog<void>(
              context: context,
              builder: (_) => const _DeleteAccountDialog(),
            ),
          ),
          const Divider(),
          ListTile(
            leading: Icon(
              Icons.logout,
              color: Theme.of(context).colorScheme.error,
            ),
            title: Text(
              'Afmelden',
              style: TextStyle(color: Theme.of(context).colorScheme.error),
            ),
            subtitle: const Text(
              'Je wallets en QR-code worden van dit toestel verwijderd.',
            ),
            onTap: () => _run(
              context,
              () => ref.read(authControllerProvider.notifier).logout(),
            ),
          ),
        ],
      ),
    );
  }

  Future<void> _editName(
    BuildContext context,
    WidgetRef ref,
    Visitor visitor,
  ) async {
    final controller = TextEditingController(text: visitor.name);
    final name = await showDialog<String>(
      context: context,
      builder: (context) => AlertDialog(
        title: const Text('Naam wijzigen'),
        content: TextField(
          controller: controller,
          autofocus: true,
          decoration: const InputDecoration(labelText: 'Naam'),
        ),
        actions: [
          TextButton(
            onPressed: () => Navigator.pop(context),
            child: const Text('Annuleren'),
          ),
          FilledButton(
            onPressed: () => Navigator.pop(context, controller.text),
            child: const Text('Opslaan'),
          ),
        ],
      ),
    );
    controller.dispose();
    if (name != null && name.trim().length >= 2 && context.mounted) {
      await _run(
        context,
        () =>
            ref.read(authControllerProvider.notifier).updateProfile(name: name),
      );
    }
  }

  static Future<void> _run(
    BuildContext context,
    Future<void> Function() action,
  ) async {
    try {
      await action();
    } on ApiException catch (e) {
      if (context.mounted) showMessage(context, e.message);
    }
  }
}

class _ChangePasswordDialog extends ConsumerStatefulWidget {
  const _ChangePasswordDialog();

  @override
  ConsumerState<_ChangePasswordDialog> createState() =>
      _ChangePasswordDialogState();
}

class _ChangePasswordDialogState extends ConsumerState<_ChangePasswordDialog> {
  final _form = GlobalKey<FormState>();
  final _current = TextEditingController();
  final _password = TextEditingController();
  Map<String, String> _errors = const {};
  bool _busy = false;

  @override
  void dispose() {
    _current.dispose();
    _password.dispose();
    super.dispose();
  }

  Future<void> _submit() async {
    if (!_form.currentState!.validate()) return;
    setState(() => _busy = true);
    try {
      await ref
          .read(authRepositoryProvider)
          .changePassword(current: _current.text, password: _password.text);
      if (!mounted) return;
      Navigator.pop(context);
      showMessage(
        context,
        'Wachtwoord gewijzigd. Je andere toestellen zijn afgemeld.',
      );
    } on ApiException catch (e) {
      setState(
        () => _errors = e.fieldErrors.isEmpty
            ? {'password': e.message}
            : e.fieldErrors,
      );
    } finally {
      if (mounted) setState(() => _busy = false);
    }
  }

  @override
  Widget build(BuildContext context) {
    return AlertDialog(
      title: const Text('Wachtwoord wijzigen'),
      content: Form(
        key: _form,
        child: Column(
          mainAxisSize: MainAxisSize.min,
          children: [
            TextFormField(
              controller: _current,
              obscureText: true,
              decoration: InputDecoration(
                labelText: 'Huidig wachtwoord',
                errorText: _errors['current_password'],
              ),
            ),
            const SizedBox(height: 12),
            TextFormField(
              controller: _password,
              obscureText: true,
              decoration: InputDecoration(
                labelText: 'Nieuw wachtwoord',
                errorText: _errors['password'],
              ),
              validator: validateNewPassword,
            ),
          ],
        ),
      ),
      actions: [
        TextButton(
          onPressed: () => Navigator.pop(context),
          child: const Text('Annuleren'),
        ),
        FilledButton(
          onPressed: _busy ? null : _submit,
          child: const Text('Wijzigen'),
        ),
      ],
    );
  }
}

final _exportProvider = FutureProvider.autoDispose<Map<String, dynamic>>(
  (ref) => ref.watch(authRepositoryProvider).exportData(),
);

/// Right of access and data portability (GDPR art. 15 and 20): the full export as the server
/// returns it, readable and copyable. Each export is registered in the access register.
class MyDataPage extends ConsumerWidget {
  const MyDataPage({super.key});

  @override
  Widget build(BuildContext context, WidgetRef ref) {
    final export = ref.watch(_exportProvider);
    final text = export.whenOrNull(
      data: (d) => const JsonEncoder.withIndent('  ').convert(d),
    );
    return Scaffold(
      appBar: AppBar(
        title: const Text('Mijn gegevens'),
        actions: [
          if (text != null)
            IconButton(
              icon: const Icon(Icons.copy),
              tooltip: 'Kopiëren',
              onPressed: () async {
                await Clipboard.setData(ClipboardData(text: text));
                if (context.mounted) {
                  showMessage(context, 'Je gegevens zijn gekopieerd.');
                }
              },
            ),
        ],
      ),
      body: export.when(
        loading: () => const LoadingView(),
        error: (e, _) => Center(
          child: Padding(
            padding: const EdgeInsets.all(24),
            child: Text(errorMessage(e), textAlign: TextAlign.center),
          ),
        ),
        data: (_) => ListView(
          padding: const EdgeInsets.all(16),
          children: [
            const Text(
              'Dit zijn al je gegevens in een leesbaar formaat (JSON). Kopieer ze om ze te bewaren of door te geven.',
            ),
            const SizedBox(height: 12),
            SelectableText(
              text!,
              style: const TextStyle(fontFamily: 'monospace', fontSize: 12),
            ),
          ],
        ),
      ),
    );
  }
}

class _DeleteAccountDialog extends ConsumerStatefulWidget {
  const _DeleteAccountDialog();

  @override
  ConsumerState<_DeleteAccountDialog> createState() =>
      _DeleteAccountDialogState();
}

class _DeleteAccountDialogState extends ConsumerState<_DeleteAccountDialog> {
  final _password = TextEditingController();
  String? _error;
  bool _busy = false;

  @override
  void dispose() {
    _password.dispose();
    super.dispose();
  }

  Future<void> _submit() async {
    if (_password.text.isEmpty) {
      setState(() => _error = 'Vul je wachtwoord in.');
      return;
    }
    setState(() {
      _busy = true;
      _error = null;
    });
    try {
      await ref
          .read(authControllerProvider.notifier)
          .deleteAccount(_password.text);
      if (mounted) Navigator.pop(context);
    } on ApiException catch (e) {
      if (mounted) {
        setState(
          () => _error = e.code == 'wallet_balance_remaining'
              ? 'Je hebt nog geld tegoed. Vraag eerst een terugbetaling aan in je wallet; daarna kan je je account verwijderen.'
              : e.message,
        );
      }
    } finally {
      if (mounted) setState(() => _busy = false);
    }
  }

  @override
  Widget build(BuildContext context) {
    final error = Theme.of(context).colorScheme.error;
    return AlertDialog(
      title: const Text('Account verwijderen?'),
      content: Column(
        mainAxisSize: MainAxisSize.min,
        crossAxisAlignment: CrossAxisAlignment.start,
        children: [
          const Text(
            'Je naam, e-mailadres, wachtwoord en toestellen worden definitief gewist. '
            'Je betalingen blijven anoniem bewaard, omdat de boekhoudwet dat vraagt. '
            'Dit kan je niet ongedaan maken.',
          ),
          const SizedBox(height: 12),
          TextField(
            controller: _password,
            obscureText: true,
            autofocus: true,
            decoration: InputDecoration(
              labelText: 'Wachtwoord ter bevestiging',
              errorText: _error,
              errorMaxLines: 4,
            ),
          ),
        ],
      ),
      actions: [
        TextButton(
          onPressed: _busy ? null : () => Navigator.pop(context),
          child: const Text('Annuleren'),
        ),
        FilledButton(
          style: FilledButton.styleFrom(backgroundColor: error),
          onPressed: _busy ? null : _submit,
          child: const Text('Verwijderen'),
        ),
      ],
    );
  }
}
