import 'package:dio/dio.dart';

import '../../features/auth/data/token_store.dart';
import '../config/app_config.dart';
import 'auth_interceptor.dart';

/// Builds the Dio instance for the EventOS API.
Dio createApiClient({
  required AppConfig config,
  required TokenStore tokens,
  void Function()? onSessionExpired,
  HttpClientAdapter? adapter,
}) {
  BaseOptions options() => BaseOptions(
    baseUrl: config.apiBaseUrl,
    connectTimeout: const Duration(seconds: 10),
    receiveTimeout: const Duration(seconds: 20),
    headers: {
      'Accept': 'application/json',
      'X-Client': 'eventos-visitor/${config.appVersion}',
    },
    contentType: Headers.jsonContentType,
  );

  final plain = Dio(options());
  final dio = Dio(options());
  if (adapter != null) {
    plain.httpClientAdapter = adapter;
    dio.httpClientAdapter = adapter;
  }
  dio.interceptors.add(
    AuthInterceptor(
      tokens: tokens,
      refreshDio: plain,
      retryDio: plain,
      onSessionExpired: onSessionExpired,
    ),
  );
  return dio;
}
