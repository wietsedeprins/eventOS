import 'dart:convert';

/// The verified config snapshot (signed by the cloud with the platform Ed25519 key).
class LocalConfig {
  LocalConfig(this.version, Map<String, dynamic> json)
      : event = json['event'] as Map<String, dynamic>,
        policy = (json['policy'] as Map).map((k, v) => MapEntry(k as String, v as int)),
        _pointsOfSale = (json['points_of_sale'] as List).cast<Map<String, dynamic>>(),
        devices = (json['devices'] as List).cast<Map<String, dynamic>>();

  factory LocalConfig.parse(String version, String data) => LocalConfig(version, jsonDecode(data) as Map<String, dynamic>);

  final String version;
  final Map<String, dynamic> event;
  final Map<String, int> policy;
  final List<Map<String, dynamic>> _pointsOfSale;
  final List<Map<String, dynamic>> devices;

  String get eventUuid => event['uuid'] as String;
  String get currency => event['currency'] as String;

  int get maxTransaction => policy['max_transaction_amount']!;
  int get maxWalletUnsynced => policy['max_wallet_unsynced_amount']!;
  int get maxTerminalUnsynced => policy['max_terminal_unsynced_amount']!;
  int get maxOfflineMinutes => policy['max_offline_minutes']!;
  int get clockSkewSeconds => policy['clock_skew_seconds']!;

  /// The point of sale a terminal belongs to, with its catalog.
  Map<String, dynamic>? pointOfSaleOf(String terminal) {
    for (final pos in _pointsOfSale) {
      for (final t in (pos['terminals'] as List).cast<Map<String, dynamic>>()) {
        if (t['uuid'] == terminal) return pos;
      }
    }
    return null;
  }

  bool terminalActive(String terminal) {
    final pos = pointOfSaleOf(terminal);
    if (pos == null || pos['active'] != true) return false;
    return (pos['terminals'] as List).cast<Map<String, dynamic>>().any((t) => t['uuid'] == terminal && t['active'] == true);
  }

  /// product uuid → catalog item {product, name, price, unit, vat, deposit}
  Map<String, Map<String, dynamic>> catalogFor(String terminal) {
    final pos = pointOfSaleOf(terminal);
    if (pos == null) return {};
    return {for (final item in (pos['catalog'] as List).cast<Map<String, dynamic>>()) item['product'] as String: item};
  }
}
