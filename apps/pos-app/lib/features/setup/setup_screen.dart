import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:material_ui/material_ui.dart';

import '../../core/cloud_setup_api.dart';
import '../../core/log.dart';
import '../../core/pos_controller.dart';

/// One-time setup by a manager, online: sign in to EventOS, choose the event, the point of sale
/// and the terminal, and register this device at the Local Server. Afterwards the manager's
/// token is revoked; cashiers only ever sign in with their kassa-PIN.
class SetupScreen extends ConsumerStatefulWidget {
  const SetupScreen({super.key});

  @override
  ConsumerState<SetupScreen> createState() => _SetupScreenState();
}

enum _Step { login, event, pointOfSale, terminal, device }

class _SetupScreenState extends ConsumerState<SetupScreen> {
  _Step _step = _Step.login;
  bool _busy = false;
  String? _error;

  late final _cloud = TextEditingController(text: ref.read(posEnvironmentProvider).cloudUri?.toString() ?? 'https://');
  final _email = TextEditingController();
  final _password = TextEditingController();
  final _name = TextEditingController(text: 'Kassa');
  final _localServer = TextEditingController(text: 'https://');

  CloudSetupApi? _api;
  List<(Choice, Choice)> _events = [];
  (Choice, Choice)? _event;
  List<TerminalChoice> _terminals = [];
  String? _pointOfSale;
  TerminalChoice? _terminal;

  @override
  void dispose() {
    for (final c in [_cloud, _email, _password, _name, _localServer]) {
      c.dispose();
    }
    if (_api?.signedIn ?? false) _api!.logout().ignore();
    super.dispose();
  }

  Future<void> _run(Future<void> Function() action) async {
    setState(() {
      _busy = true;
      _error = null;
    });
    try {
      await action();
    } on CloudException catch (e) {
      setState(() => _error = e.message);
    } on Object catch (e) {
      PosLog.info('setup.failed', {'error': e.runtimeType});
      setState(() => _error = 'Mislukt: controleer de adressen en de verbinding. ($e)');
    } finally {
      if (mounted) setState(() => _busy = false);
    }
  }

  Future<void> _login() => _run(() async {
    var base = _cloud.text.trim();
    if (!base.endsWith('/')) base = '$base/';
    final api = CloudSetupApi(Uri.parse(base));
    await api.login(_email.text.trim(), _password.text);
    _password.clear();
    _api = api;
    final events = <(Choice, Choice)>[];
    for (final org in await api.organizations()) {
      for (final e in await api.events(org.id)) {
        events.add((org, e));
      }
    }
    setState(() {
      _events = events;
      _step = _Step.event;
    });
  });

  Future<void> _chooseEvent((Choice, Choice) event) => _run(() async {
    final terminals = await _api!.terminals(event.$1.id, event.$2.id);
    setState(() {
      _event = event;
      _terminals = terminals.where((t) => t.active).toList();
      _step = _Step.pointOfSale;
    });
  });

  Future<void> _enroll() => _run(() async {
    var ls = _localServer.text.trim();
    if (!ls.endsWith('/')) ls = '$ls/';
    await ref
        .read(posControllerProvider.notifier)
        .enroll(
          cloud: _api!,
          organization: _event!.$1.id,
          event: _event!.$2.id,
          terminal: _terminal!,
          name: _name.text.trim().isEmpty ? 'Kassa' : _name.text.trim(),
          localServer: Uri.parse(ls),
        );
    _api = null;
  });

  void _back() => setState(() {
    _error = null;
    _step = _Step.values[_step.index - 1];
  });

  @override
  Widget build(BuildContext context) {
    final pointsOfSale = <String, String>{for (final t in _terminals) t.pointOfSale: t.pointOfSaleName};
    return Scaffold(
      appBar: AppBar(
        title: const Text('Toestel instellen'),
        leading: _step.index > 1 && !_busy ? IconButton(icon: const Icon(Icons.arrow_back), onPressed: _back, tooltip: 'Terug') : null,
      ),
      body: SafeArea(
        child: Center(
          child: ConstrainedBox(
            constraints: const BoxConstraints(maxWidth: 560),
            child: ListView(
              padding: const EdgeInsets.all(24),
              children: [
                Text(switch (_step) {
                  _Step.login => '1 · Aanmelden als beheerder',
                  _Step.event => '2 · Evenement',
                  _Step.pointOfSale => '3 · Verkooppunt',
                  _Step.terminal => '4 · Terminal',
                  _Step.device => '5 · Toestel registreren',
                }, style: Theme.of(context).textTheme.headlineSmall),
                const SizedBox(height: 16),
                if (_error != null)
                  Padding(
                    padding: const EdgeInsets.only(bottom: 16),
                    child: Text(
                      _error!,
                      key: const Key('setup-error'),
                      style: TextStyle(color: Theme.of(context).colorScheme.error, fontSize: 16),
                    ),
                  ),
                ...switch (_step) {
                  _Step.login => [
                    const Text('Eenmalig, met internet. Een eventmanager of organisatiebeheerder koppelt dit toestel aan een terminal.'),
                    const SizedBox(height: 16),
                    TextField(
                      key: const Key('setup-cloud'),
                      controller: _cloud,
                      decoration: const InputDecoration(labelText: 'EventOS API-adres'),
                      keyboardType: TextInputType.url,
                    ),
                    const SizedBox(height: 12),
                    TextField(
                      key: const Key('setup-email'),
                      controller: _email,
                      decoration: const InputDecoration(labelText: 'E-mailadres'),
                      keyboardType: TextInputType.emailAddress,
                      autocorrect: false,
                    ),
                    const SizedBox(height: 12),
                    TextField(
                      key: const Key('setup-password'),
                      controller: _password,
                      decoration: const InputDecoration(labelText: 'Wachtwoord'),
                      obscureText: true,
                    ),
                    const SizedBox(height: 20),
                    FilledButton(key: const Key('setup-login'), onPressed: _busy ? null : _login, child: const Text('Aanmelden')),
                  ],
                  _Step.event => [
                    if (_events.isEmpty) const Text('Geen evenementen gevonden waarvoor je kassa\'s mag beheren.'),
                    for (final e in _events)
                      Card(
                        child: ListTile(
                          key: Key('event-${e.$2.id}'),
                          title: Text(e.$2.name, style: const TextStyle(fontSize: 20)),
                          subtitle: Text('${e.$1.name} · ${e.$2.detail ?? ''}'),
                          trailing: const Icon(Icons.chevron_right),
                          onTap: _busy ? null : () => _chooseEvent(e),
                        ),
                      ),
                  ],
                  _Step.pointOfSale => [
                    if (pointsOfSale.isEmpty) const Text('Dit evenement heeft geen actieve terminals.'),
                    for (final p in pointsOfSale.entries)
                      Card(
                        child: ListTile(
                          key: Key('pos-${p.key}'),
                          title: Text(p.value, style: const TextStyle(fontSize: 20)),
                          subtitle: Text('${_terminals.where((t) => t.pointOfSale == p.key).length} terminal(s)'),
                          trailing: const Icon(Icons.chevron_right),
                          onTap: () => setState(() {
                            _pointOfSale = p.key;
                            _step = _Step.terminal;
                          }),
                        ),
                      ),
                  ],
                  _Step.terminal => [
                    for (final t in _terminals.where((t) => t.pointOfSale == _pointOfSale))
                      Card(
                        child: ListTile(
                          key: Key('terminal-${t.id}'),
                          title: Text(t.name, style: const TextStyle(fontSize: 20)),
                          trailing: const Icon(Icons.chevron_right),
                          onTap: () => setState(() {
                            _terminal = t;
                            _name.text = '${t.pointOfSaleName} · ${t.name}';
                            _step = _Step.device;
                          }),
                        ),
                      ),
                  ],
                  _Step.device => [
                    Text('${_event!.$2.name} · ${_terminal!.pointOfSaleName} · ${_terminal!.name}', style: const TextStyle(fontSize: 18)),
                    const SizedBox(height: 16),
                    TextField(
                      key: const Key('setup-name'),
                      controller: _name,
                      decoration: const InputDecoration(labelText: 'Naam van dit toestel'),
                    ),
                    const SizedBox(height: 12),
                    TextField(
                      key: const Key('setup-local-server'),
                      controller: _localServer,
                      decoration: const InputDecoration(labelText: 'Adres van de EventOS Local Server', helperText: 'bv. https://192.168.1.10:8443/'),
                      keyboardType: TextInputType.url,
                    ),
                    const SizedBox(height: 20),
                    FilledButton.icon(
                      key: const Key('setup-enroll'),
                      onPressed: _busy ? null : _enroll,
                      icon: const Icon(Icons.verified_user),
                      label: const Text('Registreren'),
                    ),
                    const SizedBox(height: 12),
                    const Text(
                      'Het toestel maakt een eigen sleutel aan (bewaard in de beveiligde opslag van het toestel) en krijgt een certificaat van de Local Server.',
                    ),
                  ],
                },
                if (_busy)
                  const Padding(
                    padding: EdgeInsets.all(24),
                    child: Center(child: CircularProgressIndicator()),
                  ),
              ],
            ),
          ),
        ),
      ),
    );
  }
}
