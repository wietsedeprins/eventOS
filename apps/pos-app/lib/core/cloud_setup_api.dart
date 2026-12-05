import 'dart:convert';
import 'dart:io';

class CloudException implements Exception {
  CloudException(this.status, this.code, this.message);
  final int status;
  final String code;
  final String message;

  @override
  String toString() => 'CloudException($status, $code)';
}

class Choice {
  Choice(this.id, this.name, [this.detail]);
  final String id;
  final String name;
  final String? detail;
}

class TerminalChoice extends Choice {
  TerminalChoice(super.id, super.name, this.pointOfSale, this.pointOfSaleName, {this.active = true});
  final String pointOfSale;
  final String pointOfSaleName;
  final bool active;
}

class DeviceRegistration {
  DeviceRegistration(this.device, this.enrollmentCode, this.caCertificate);
  final String device;
  final String enrollmentCode;
  final String caCertificate;
}

/// One-time device setup by a manager, online: sign in to the EventOS cloud, pick the event,
/// point of sale and terminal, register the device. The manager's token only lives in memory
/// during setup and is revoked afterwards ([logout]); the POS never keeps a cloud credential.
class CloudSetupApi {
  CloudSetupApi(this.baseUri);

  /// e.g. https://api.eventos.app/api/v1/
  final Uri baseUri;
  String? _token;
  final HttpClient _http = HttpClient()..connectionTimeout = const Duration(seconds: 10);

  bool get signedIn => _token != null;

  Future<Map<String, dynamic>> _call(String method, String path, [Map<String, Object?>? body]) async {
    final req = await _http.openUrl(method, baseUri.resolve(path));
    req.headers.set(HttpHeaders.acceptHeader, 'application/json');
    if (_token != null) req.headers.set(HttpHeaders.authorizationHeader, 'Bearer $_token');
    if (body != null) {
      req.headers.contentType = ContentType.json;
      req.write(jsonEncode(body));
    }
    final res = await req.close().timeout(const Duration(seconds: 20));
    final text = await res.transform(utf8.decoder).join();
    final json = text.isEmpty ? <String, dynamic>{} : jsonDecode(text) as Map<String, dynamic>;
    if (res.statusCode >= 400) {
      throw CloudException(res.statusCode, json['code'] as String? ?? 'http_${res.statusCode}', json['message'] as String? ?? 'Fout ${res.statusCode}');
    }
    return json;
  }

  Future<String> login(String email, String password, {String deviceName = 'EventOS POS (setup)'}) async {
    final body = await _call('POST', 'auth/login', {'email': email, 'password': password, 'device_name': deviceName});
    _token = (body['auth'] as Map)['token'] as String;
    return ((body['data'] as Map)['name'] as String?) ?? email;
  }

  Future<void> logout() async {
    if (_token == null) return;
    try {
      await _call('POST', 'auth/logout');
    } finally {
      _token = null;
      _http.close(force: true);
    }
  }

  Future<List<Choice>> organizations() async {
    final body = await _call('GET', 'me/organizations');
    return [
      for (final m in (body['data'] as List).cast<Map>()) Choice((m['organization'] as Map)['id'] as String, (m['organization'] as Map)['name'] as String),
    ];
  }

  Future<List<Choice>> events(String organization) async {
    final body = await _call('GET', 'organizations/$organization/events?per_page=100');
    return [
      for (final e in (body['data'] as List).cast<Map>())
        if (e['status'] != 'archived' && e['status'] != 'cancelled') Choice(e['id'] as String, e['name'] as String, e['status'] as String?),
    ];
  }

  /// Terminals the manager may use, with their point of sale.
  Future<List<TerminalChoice>> terminals(String organization, String event) async {
    final body = await _call('GET', 'organizations/$organization/events/$event/pos/terminals');
    return [
      for (final t in (body['data'] as List).cast<Map>())
        TerminalChoice(
          t['id'] as String,
          t['name'] as String,
          (t['point_of_sale'] as Map)['id'] as String,
          (t['point_of_sale'] as Map)['name'] as String,
          active: t['status'] == 'active' && (t['point_of_sale'] as Map)['is_active'] != false,
        ),
    ];
  }

  Future<DeviceRegistration> registerDevice(String organization, String event, String terminal, String name) async {
    final body = await _call('POST', 'organizations/$organization/events/$event/edge/devices', {'terminal': terminal, 'name': name});
    final data = body['data'] as Map;
    return DeviceRegistration(data['id'] as String, data['enrollment_code'] as String, data['ca_certificate'] as String);
  }
}
