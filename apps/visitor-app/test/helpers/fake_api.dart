import 'dart:convert';
import 'dart:typed_data';

import 'package:dio/dio.dart';

typedef Handler = FakeResponse Function(RequestOptions request);

class FakeResponse {
  const FakeResponse(this.status, [this.body]);

  final int status;
  final Object? body;
}

/// Dio adapter that answers from registered handlers and records every request.
/// `offline = true` simulates no network at all.
class FakeApi implements HttpClientAdapter {
  final Map<String, Handler> _handlers = {};
  final List<RequestOptions> requests = [];
  bool offline = false;

  void on(String method, String path, Handler handler) =>
      _handlers['${method.toUpperCase()} $path'] = handler;

  void reply(String method, String path, int status, [Object? body]) =>
      on(method, path, (_) => FakeResponse(status, body));

  List<RequestOptions> called(String method, String path) => requests
      .where(
        (r) => r.method == method.toUpperCase() && r.uri.path.endsWith(path),
      )
      .toList();

  @override
  Future<ResponseBody> fetch(
    RequestOptions options,
    Stream<Uint8List>? requestStream,
    Future<void>? cancelFuture,
  ) async {
    requests.add(options);
    if (offline) {
      throw DioException.connectionError(
        requestOptions: options,
        reason: 'offline (test)',
      );
    }
    final path = options.uri.path.replaceFirst('/api/v1', '');
    final handler = _handlers['${options.method} $path'];
    final response =
        handler?.call(options) ??
        const FakeResponse(404, {
          'title': 'Niet gevonden.',
          'code': 'not_found',
          'status': 404,
        });
    return ResponseBody.fromString(
      response.body == null ? '' : jsonEncode(response.body),
      response.status,
      headers: {
        Headers.contentTypeHeader: [Headers.jsonContentType],
      },
    );
  }

  @override
  void close({bool force = false}) {}
}

Map<String, dynamic> authJson({
  String access = 'access-1',
  String refresh = 'refresh-1',
  Duration ttl = const Duration(minutes: 15),
}) => {
  'token_type': 'Bearer',
  'access_token': access,
  'access_token_expires_at': DateTime.now().add(ttl).toUtc().toIso8601String(),
  'refresh_token': refresh,
  'refresh_token_expires_at': DateTime.now()
      .add(const Duration(days: 60))
      .toUtc()
      .toIso8601String(),
  'device_id': '01a242ff-15be-773b-9e7a-5b750ce12718',
};

const visitorJson = {
  'id': '01a242fe-ece3-79db-a3a0-1e9e8ebab63e',
  'name': 'Noor Vermeulen',
  'email': 'bezoeker@eventos.test',
  'locale': 'nl',
  'email_verified': true,
};
