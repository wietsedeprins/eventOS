import 'dart:async';
import 'dart:convert';

import 'package:eventos_offline/eventos_offline.dart';

import 'authorizer.dart';
import 'cloud.dart';
import 'config.dart';
import 'store.dart';

/// Store-and-forward with EventOS Cloud. Every step is safe to interrupt and repeat:
///  - heartbeat           marks the last cloud contact (drives the offline time limit);
///  - config              signed snapshot, applied only after Ed25519 verification;
///  - push                local ledger → cloud in batches; an interrupted batch is resent with
///                        the SAME batch uuid and records (cloud is idempotent per batch and tx);
///  - allocation states   recalls / closed allocations from the cloud freeze local spending;
///  - settle              frozen or expired allocations without unsynced payments are released;
///  - allocate            new signed grants (request idempotency key persisted before the call).
class SyncWorker {
  SyncWorker(this.store, this.cloud, this.authorizer, this.verifier, {this.interval = const Duration(seconds: 5), this.log});

  final Store store;
  final CloudClient cloud;
  final Authorizer authorizer;
  final PlatformVerifier verifier;
  final Duration interval;
  final void Function(String)? log;

  Timer? _timer;
  bool _running = false;

  void start() {
    _timer?.cancel();
    _timer = Timer.periodic(interval, (_) => runOnce());
    unawaited(runOnce());
  }

  void stop() => _timer?.cancel();

  /// One full round. Returns false when the cloud was unreachable.
  Future<bool> runOnce() async {
    if (_running) return true;
    _running = true;
    try {
      // Transactions first: getting authorized sales to the cloud matters more than anything
      // else, and each step needs a full round trip on a flaky link.
      await push();
      await heartbeat();
      await refreshConfig();
      await syncAllocations();
      await allocate();
      store.setMeta('cloud_state', 'up');
      return true;
    } on CloudUnavailable catch (e) {
      if (store.meta('cloud_state') != 'down') log?.call('cloud unreachable: ${e.reason}');
      store.setMeta('cloud_state', 'down');
      return false;
    } on CloudError catch (e) {
      log?.call('cloud error: $e');
      store.audit('sync.error', detail: {'status': e.status, 'code': e.code});
      return true;
    } finally {
      _running = false;
    }
  }

  Future<void> heartbeat() async {
    final pending = store.db.select("SELECT COUNT(*) AS n FROM transactions WHERE sync_status = 'pending'").first['n'] as int;
    await cloud.post('heartbeat', {
      'unsynced': pending,
      'last_server_seq': store.metaInt('server_seq'),
      'mode': 'online',
      'config_version': authorizer.config?.version,
      'software_version': '0.6.0',
    });
  }

  Future<void> refreshConfig() async {
    final current = authorizer.config?.version;
    final res = (await cloud.get('config${current != null ? '?version=$current' : ''}'))['data'] as Map<String, dynamic>;
    if (res['unchanged'] == true) return;
    final data = res['data'] as String, signature = res['signature'] as String;
    if (!await verifier.verify(data, signature)) {
      store.audit('config.rejected', detail: {'reason': 'invalid_signature'});
      log?.call('config signature INVALID — ignored');
      return;
    }
    final json = jsonDecode(data) as Map<String, dynamic>;
    if (json['type'] != 'edge_config' || (json['server'] as Map)['uuid'] != store.meta('server') || (json['event'] as Map)['uuid'] != store.meta('event')) {
      store.audit('config.rejected', detail: {'reason': 'binding'});
      return;
    }
    applyConfig(json['version'] as String, data, signature);
  }

  void applyConfig(String version, String data, String signature) {
    final config = LocalConfig.parse(version, data);
    store.immediate(() {
      store.db.execute(
          'INSERT INTO config (id, version, data, signature, received_at) VALUES (1, ?, ?, ?, ?) '
          'ON CONFLICT(id) DO UPDATE SET version = excluded.version, data = excluded.data, signature = excluded.signature, received_at = excluded.received_at',
          [version, data, signature, protocolTime(DateTime.now())]);
      for (final d in config.devices) {
        store.db.execute(
          'INSERT INTO devices (uuid, terminal, name, status, fingerprint, public_key, revoked_at) VALUES (?, ?, ?, ?, ?, ?, ?) '
          'ON CONFLICT(uuid) DO UPDATE SET terminal = excluded.terminal, name = excluded.name, status = excluded.status, '
          'fingerprint = excluded.fingerprint, public_key = excluded.public_key, revoked_at = excluded.revoked_at',
          [d['uuid'], d['terminal'], d['name'], d['status'], d['fingerprint'], d['public_key'], d['revoked_at']],
        );
      }
      store.audit('config.applied', detail: {'version': version, 'devices': config.devices.length});
    });
    authorizer.config = config;
  }

  Future<int> push() async {
    var sent = 0;
    for (var round = 0; round < 50; round++) {
      final batch = store.immediate(() {
        final open = store.db.select("SELECT uuid FROM batches WHERE status = 'open' ORDER BY created_at LIMIT 1");
        if (open.isNotEmpty) return open.first['uuid'] as String;
        final rows = store.db.select("SELECT tx FROM transactions WHERE sync_status = 'pending' AND batch IS NULL ORDER BY server_seq LIMIT 200");
        if (rows.isEmpty) return null;
        final uuid = uuidV7();
        store.db.execute("INSERT INTO batches (uuid, created_at, status) VALUES (?, ?, 'open')", [uuid, protocolTime(DateTime.now())]);
        for (final r in rows) {
          store.db.execute('UPDATE transactions SET batch = ? WHERE tx = ?', [uuid, r['tx']]);
        }
        return uuid;
      });
      if (batch == null) return sent;

      final records = store.db.select(
          'SELECT tx, device_payload, device_signature, server_payload, server_signature FROM transactions WHERE batch = ? ORDER BY server_seq', [batch]);
      final List<dynamic> results;
      try {
        results = ((await cloud.post('sync/batches', {
          'batch_uuid': batch,
          'records': [
            for (final r in records)
              {
                'device_payload': r['device_payload'],
                'device_signature': r['device_signature'],
                'server_payload': r['server_payload'],
                'server_signature': r['server_signature']
              },
          ],
        }))['data'] as Map<String, dynamic>)['results'] as List<dynamic>;
      } on CloudError catch (e) {
        if (e.code == 'batch_reused') {
          // Should not happen; release the records into a fresh batch (per-tx idempotency holds).
          store.immediate(() {
            store.db.execute('UPDATE transactions SET batch = NULL WHERE batch = ?', [batch]);
            store.db.execute("UPDATE batches SET status = 'done' WHERE uuid = ?", [batch]);
          });
          continue;
        }
        rethrow;
      }

      store.immediate(() {
        final now = protocolTime(DateTime.now());
        for (final result in results.cast<Map<String, dynamic>>()) {
          final tx = records[result['index'] as int]['tx'];
          final status = result['status'] == 'rejected' ? 'rejected' : 'synced';
          store.db.execute('UPDATE transactions SET sync_status = ?, sync_result = ?, synced_at = ? WHERE tx = ?', [status, jsonEncode(result), now, tx]);
          if (status == 'rejected' || result['status'] == 'conflict') {
            store.audit('sync.${result['status']}', tx: tx as String, detail: result);
          }
        }
        store.db.execute("UPDATE batches SET status = 'done' WHERE uuid = ?", [batch]);
      });
      sent += records.length;
      log?.call('synced batch $batch: ${records.length} record(s)');
    }
    return sent;
  }

  Future<void> syncAllocations() async {
    final states = (await cloud.get('allocations'))['data'] as List<dynamic>;
    store.immediate(() {
      for (final s in states.cast<Map<String, dynamic>>()) {
        final uuid = s['allocation'] as String;
        if (s['recall'] == true) {
          final changed = store.db.select("UPDATE allocations SET status = 'frozen' WHERE uuid = ? AND status = 'active' RETURNING uuid", [uuid]);
          if (changed.isNotEmpty) store.audit('allocation.recalled', detail: {'allocation': uuid});
        }
        if (s['status'] != 'active') {
          final changed = store.db.select("UPDATE allocations SET status = 'closed' WHERE uuid = ? AND status IN ('active', 'frozen') RETURNING uuid", [uuid]);
          if (changed.isNotEmpty) store.audit('allocation.closed_by_cloud', detail: {'allocation': uuid, 'status': s['status']});
        }
      }
      // Expired here: no more spending, settle as soon as everything is synced.
      store.db.execute("UPDATE allocations SET status = 'frozen' WHERE status = 'active' AND expires_at <= ?", [protocolTime(DateTime.now())]);
    });

    final toSettle = store.db.select('''SELECT a.uuid, a.consumed, a.tx_count FROM allocations a WHERE a.status = 'frozen'
        AND NOT EXISTS (SELECT 1 FROM transactions t WHERE t.allocation = a.uuid AND t.sync_status = 'pending')''');
    for (final a in toSettle) {
      try {
        final res = (await cloud.post('allocations/${a['uuid']}/release', {'consumed_amount': a['consumed'], 'transaction_count': a['tx_count']}))['data']
            as Map<String, dynamic>;
        if (res['status'] != 'active') {
          store.db.execute("UPDATE allocations SET status = 'settled' WHERE uuid = ?", [a['uuid']]);
          store.audit('allocation.settled', detail: res);
        }
      } on CloudError catch (e) {
        store.audit('allocation.settle_refused', detail: {'allocation': a['uuid'], 'code': e.code});
      }
    }
  }

  Future<int> allocate() async {
    var received = 0;
    for (var round = 0; round < 20; round++) {
      var key = store.meta('allocation_request_key');
      if (key == null) {
        key = 'ls-${uuidV7().replaceAll('-', '')}';
        store.setMeta('allocation_request_key', key);
      }
      final data = (await cloud.post('allocations', {'idempotency_key': key}))['data'] as Map<String, dynamic>;
      for (final grant in (data['allocations'] as List).cast<Map<String, dynamic>>()) {
        if (await _acceptGrant(grant['data'] as String, grant['signature'] as String)) received++;
      }
      store.db.execute("DELETE FROM meta WHERE key = 'allocation_request_key'");
      if (data['more'] != true) break;
    }
    if (received > 0) log?.call('received $received allocation(s)');
    return received;
  }

  Future<bool> _acceptGrant(String data, String signature) async {
    if (!await verifier.verify(data, signature)) {
      store.audit('allocation.rejected', detail: {'reason': 'invalid_signature'});
      return false;
    }
    final g = jsonDecode(data) as Map<String, dynamic>;
    if (g['type'] != 'allocation' || g['server'] != store.meta('server') || g['event'] != store.meta('event') || g['amount'] is! int) {
      store.audit('allocation.rejected', detail: {'reason': 'binding'});
      return false;
    }
    return store.immediate(() {
      final inserted = store.db.select(
        "INSERT INTO allocations (uuid, wallet, amount, expires_at, grant_data, grant_signature, received_at) VALUES (?, ?, ?, ?, ?, ?, ?) ON CONFLICT(uuid) DO NOTHING RETURNING uuid",
        [g['allocation'], g['wallet'], g['amount'], g['expires_at'], data, signature, protocolTime(DateTime.now())],
      );
      for (final m in (g['media'] as List).cast<Map<String, dynamic>>()) {
        store.db.execute(
            'INSERT INTO media (uuid, wallet, secret) VALUES (?, ?, ?) ON CONFLICT(uuid) DO UPDATE SET secret = excluded.secret, wallet = excluded.wallet',
            [m['uuid'], g['wallet'], m['secret']]);
      }
      if (inserted.isNotEmpty) store.audit('allocation.received', detail: {'allocation': g['allocation'], 'wallet': g['wallet'], 'amount': g['amount']});
      return inserted.isNotEmpty;
    });
  }

  /// Local ledger vs the cloud's figures, per allocation.
  Future<Map<String, Object?>> reconcile() async {
    final cloudData = (await cloud.get('reconciliation'))['data'] as Map<String, dynamic>;
    final byUuid = {for (final a in (cloudData['allocations'] as List).cast<Map<String, dynamic>>()) a['allocation'] as String: a};
    final differences = <Map<String, Object?>>[];
    var checked = 0;
    for (final local in store.db.select('SELECT uuid, amount, consumed, tx_count FROM allocations')) {
      checked++;
      final remote = byUuid[local['uuid']];
      final unsynced =
          store.db.select("SELECT COUNT(*) AS n FROM transactions WHERE allocation = ? AND sync_status != 'synced'", [local['uuid']]).first['n'] as int;
      if (remote == null) {
        differences.add({'allocation': local['uuid'], 'issue': 'unknown_in_cloud'});
      } else if (remote['known_amount'] != local['consumed'] || remote['known_count'] != local['tx_count']) {
        differences.add({
          'allocation': local['uuid'],
          'issue': unsynced > 0 ? 'not_yet_synced' : 'mismatch',
          'local_consumed': local['consumed'],
          'cloud_known': remote['known_amount'],
          'local_count': local['tx_count'],
          'cloud_count': remote['known_count'],
        });
      }
    }
    final chainOk = cloudData['last_server_seq'] == store.metaInt('server_seq') && cloudData['last_record_hash'] == store.meta('last_hash');
    return {
      'allocations_checked': checked,
      'differences': differences,
      'chain_head_matches': chainOk,
      'local_server_seq': store.metaInt('server_seq'),
      'cloud_server_seq': cloudData['last_server_seq']
    };
  }
}
