import 'dart:isolate';

import 'package:bcrypt/bcrypt.dart';
import 'package:eventos_offline/eventos_offline.dart';

import 'authorizer.dart';
import 'store.dart';

/// Staff sign-in on POS devices (docs/adr/0008-staff-sign-in-on-pos-devices.md).
///
/// The signed config lists, per terminal, the staff who may work it (assignment to the terminal
/// or its point of sale, or POS management rights) with the bcrypt hash of their kassa-PIN. The
/// local server verifies the PIN — also without internet — and keeps one session per device. A
/// payment is only authorized for the staff member signed in on that device, and only while
/// they are still allowed on its terminal.
///
/// Brute force: after [maxFailures] wrong PINs for a staff member on a device, sign-in for that
/// pair is locked for [lockMinutes]; after [maxDeviceFailures] on one device (any staff), the
/// device is locked too. PINs are never stored or logged; bcrypt runs in a separate isolate so a
/// sign-in never delays payments.
class StaffAuth {
  StaffAuth(this.store, this.authorizer);

  final Store store;
  final Authorizer authorizer;

  static const maxFailures = 5;
  static const maxDeviceFailures = 20;
  static const lockMinutes = 5;
  static const sessionHours = 12;
  static const _anyStaff = '*';

  DateTime now() => authorizer.now();

  /// Names only: the hashes never leave the local server.
  List<Map<String, String>> list(String terminal) {
    final config = authorizer.config;
    if (config == null) return const [];
    return [
      for (final s in config.staffFor(terminal).values) {'user': s['user'] as String, 'name': s['name'] as String},
    ]..sort((a, b) => a['name']!.toLowerCase().compareTo(b['name']!.toLowerCase()));
  }

  Future<Decision> signIn(Map<String, Object?> device, Object? body) async {
    final deviceUuid = device['uuid'] as String;
    if (body is! Map || body['staff'] is! String || body['pin'] is! String || !RegExp(r'^\d{4,8}$').hasMatch(body['pin'] as String)) {
      return Decision.decline(422, DeclineCode.invalidRequest, 'Kies een medewerker en geef de kassa-PIN in.');
    }
    final staffUuid = body['staff'] as String;
    final staff = authorizer.config?.staffFor(device['terminal'] as String)[staffUuid];
    if (staff == null) {
      store.audit('staff.sign_in_refused', device: deviceUuid, detail: {'staff': staffUuid, 'code': DeclineCode.staffNotAllowed});
      return Decision.decline(403, DeclineCode.staffNotAllowed, 'Deze medewerker mag niet aan deze terminal werken.');
    }
    final locked = _lockedUntil(deviceUuid, staffUuid) ?? _lockedUntil(deviceUuid, _anyStaff);
    if (locked != null) {
      return Decision.decline(429, DeclineCode.pinLocked, 'Te veel foute pogingen. Probeer later opnieuw.', {'retry_after': protocolTime(locked)});
    }

    final hash = (staff['pin_hash'] as String).replaceFirst(r'$2y$', r'$2b$');
    final pin = body['pin'] as String;
    final ok = await _verify(pin, hash);

    return store.immediate(() {
      if (!ok) {
        final pair = _fail(deviceUuid, staffUuid, maxFailures);
        _fail(deviceUuid, _anyStaff, maxDeviceFailures);
        store.audit('staff.sign_in_failed', device: deviceUuid, detail: {'staff': staffUuid, 'failures': pair});
        return Decision.decline(401, DeclineCode.invalidPin, 'Foute kassa-PIN.', {'attempts_left': (maxFailures - pair).clamp(0, maxFailures)});
      }
      store.db.execute('DELETE FROM pin_attempts WHERE device = ? AND staff IN (?, ?)', [deviceUuid, staffUuid, _anyStaff]);
      final expires = now().add(const Duration(hours: sessionHours));
      store.db.execute(
        'INSERT INTO staff_sessions (device, staff, name, signed_in_at, expires_at) VALUES (?, ?, ?, ?, ?) '
        'ON CONFLICT(device) DO UPDATE SET staff = excluded.staff, name = excluded.name, signed_in_at = excluded.signed_in_at, expires_at = excluded.expires_at',
        [deviceUuid, staffUuid, staff['name'], protocolTime(now()), protocolTime(expires)],
      );
      store.audit('staff.signed_in', device: deviceUuid, detail: {'staff': staffUuid});
      return Decision(200, {
        'data': {'staff': staffUuid, 'name': staff['name'], 'expires_at': protocolTime(expires)}
      });
    });
  }

  /// Top-level style (captures only the two strings) so it can run in another isolate.
  static Future<bool> _verify(String pin, String hash) => Isolate.run(() {
        try {
          return BCrypt.checkpw(pin, hash);
        } catch (_) {
          return false;
        }
      });

  void signOut(String deviceUuid) {
    store.immediate(() {
      final deleted = store.db.select('DELETE FROM staff_sessions WHERE device = ? RETURNING staff', [deviceUuid]);
      if (deleted.isNotEmpty) store.audit('staff.signed_out', device: deviceUuid, detail: {'staff': deleted.first['staff']});
    });
  }

  /// The active session of the device, if any (expired sessions do not count).
  Map<String, Object?>? session(String deviceUuid) {
    final rows = store.db.select('SELECT staff, name, expires_at FROM staff_sessions WHERE device = ? AND expires_at > ?', [deviceUuid, protocolTime(now())]);
    return rows.isEmpty ? null : Map<String, Object?>.from(rows.first);
  }

  DateTime? _lockedUntil(String device, String staff) {
    final rows =
        store.db.select('SELECT locked_until FROM pin_attempts WHERE device = ? AND staff = ? AND locked_until > ?', [device, staff, protocolTime(now())]);
    return rows.isEmpty ? null : parseProtocolTime(rows.first['locked_until']);
  }

  /// Counts a failure; locks the pair once [limit] is reached. Returns the failure count.
  int _fail(String device, String staff, int limit) {
    final row = store.db.select(
      'INSERT INTO pin_attempts (device, staff, failures) VALUES (?, ?, 1) '
      'ON CONFLICT(device, staff) DO UPDATE SET failures = failures + 1 RETURNING failures',
      [device, staff],
    ).first;
    final failures = row['failures'] as int;
    if (failures >= limit) {
      store.db.execute('UPDATE pin_attempts SET failures = 0, locked_until = ? WHERE device = ? AND staff = ?',
          [protocolTime(now().add(const Duration(minutes: lockMinutes))), device, staff]);
      store.audit('staff.pin_locked', device: device, detail: {'staff': staff});
    }
    return failures;
  }
}
