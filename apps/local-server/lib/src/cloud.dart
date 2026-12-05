import 'dart:async';
import 'dart:convert';
import 'dart:io';

/// The cloud could not be reached (no internet, timeout, 5xx): try again later.
class CloudUnavailable implements Exception {
  CloudUnavailable(this.reason);
  final String reason;
  @override
  String toString() => 'CloudUnavailable($reason)';
}

/// The cloud answered with a definitive error (4xx problem+json).
class CloudError implements Exception {
  CloudError(this.status, this.body);
  final int status;
  final Map<String, dynamic> body;
  String? get code => body['code'] as String?;
  @override
  String toString() => 'CloudError($status, $code)';
}

/// Edge API client (EventOS Cloud). Outbound HTTPS only; the cloud never connects to the site.
class CloudClient {
  CloudClient(this.baseUri, {this.token, this.onContact, this.timeout = const Duration(seconds: 10)});

  final Uri baseUri;
  String? token;
  final void Function()? onContact;
  final Duration timeout;

  Future<Map<String, dynamic>> get(String path) => _send('GET', path, null);

  Future<Map<String, dynamic>> post(String path, Object body) => _send('POST', path, body);

  Future<Map<String, dynamic>> _send(String method, String path, Object? body) async {
    final client = HttpClient()..connectionTimeout = timeout;
    try {
      final req = await client.openUrl(method, baseUri.resolve(path)).timeout(timeout);
      req.headers.set(HttpHeaders.acceptHeader, 'application/json');
      if (token != null) req.headers.set(HttpHeaders.authorizationHeader, 'Bearer $token');
      if (body != null) {
        req.headers.contentType = ContentType.json;
        req.add(utf8.encode(jsonEncode(body)));
      }
      final res = await req.close().timeout(timeout);
      final text = await res.transform(utf8.decoder).join().timeout(timeout);
      if (res.statusCode >= 500) throw CloudUnavailable('HTTP ${res.statusCode}');
      onContact?.call();
      final decoded = text.isEmpty ? <String, dynamic>{} : jsonDecode(text) as Map<String, dynamic>;
      if (res.statusCode >= 400) throw CloudError(res.statusCode, decoded);
      return decoded;
    } on CloudError {
      rethrow;
    } on CloudUnavailable {
      rethrow;
    } on Object catch (e) {
      throw CloudUnavailable(e.toString());
    } finally {
      client.close(force: true);
    }
  }
}
