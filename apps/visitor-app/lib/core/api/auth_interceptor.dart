import 'package:dio/dio.dart';

import '../../features/auth/data/token_store.dart';
import '../../features/auth/domain/auth_tokens.dart';

/// Adds the access token to every request and transparently refreshes it.
///
/// - Proactive: an (almost) expired access token is refreshed before the request.
/// - Reactive: on a 401 the token is refreshed once and the request retried.
/// - Refresh tokens rotate; if refreshing is refused the session ends
///   ([onSessionExpired]) and local tokens are deleted.
/// Concurrent requests share one refresh call (QueuedInterceptor + shared future).
class AuthInterceptor extends QueuedInterceptor {
  AuthInterceptor({
    required this.tokens,
    required this.refreshDio,
    required this.retryDio,
    this.onSessionExpired,
  });

  static const skipAuth = 'skip_auth';
  static const _retried = 'auth_retried';

  final TokenStore tokens;

  /// Dio without this interceptor, used for the refresh call itself.
  final Dio refreshDio;

  /// Dio used to retry the original request.
  final Dio retryDio;
  final void Function()? onSessionExpired;

  Future<AuthTokens?>? _refreshing;

  @override
  Future<void> onRequest(
    RequestOptions options,
    RequestInterceptorHandler handler,
  ) async {
    if (options.extra[skipAuth] == true) return handler.next(options);

    var current = await tokens.read();
    if (current != null && current.accessTokenExpired()) {
      current = await _refresh(current);
    }
    if (current != null) {
      options.headers['Authorization'] = 'Bearer ${current.accessToken}';
    }
    handler.next(options);
  }

  @override
  Future<void> onError(
    DioException err,
    ErrorInterceptorHandler handler,
  ) async {
    final request = err.requestOptions;
    if (err.response?.statusCode != 401 ||
        request.extra[skipAuth] == true ||
        request.extra[_retried] == true) {
      return handler.next(err);
    }

    final current = await tokens.read();
    if (current == null) return handler.next(err);

    // Another request may already have refreshed while this one was in flight.
    final sentWith = request.headers['Authorization'];
    final refreshed = sentWith == 'Bearer ${current.accessToken}'
        ? await _refresh(current)
        : current;
    if (refreshed == null) return handler.next(err);

    try {
      final retry = request.copyWith(
        headers: {
          ...request.headers,
          'Authorization': 'Bearer ${refreshed.accessToken}',
        },
        extra: {...request.extra, _retried: true, skipAuth: true},
      );
      handler.resolve(await retryDio.fetch<dynamic>(retry));
    } on DioException catch (e) {
      handler.next(e);
    }
  }

  Future<AuthTokens?> _refresh(AuthTokens current) {
    return _refreshing ??= _doRefresh(current)
        .whenComplete(() => _refreshing = null);
  }

  Future<AuthTokens?> _doRefresh(AuthTokens current) async {
    if (current.refreshTokenExpired()) {
      await _expire();
      return null;
    }
    try {
      final response = await refreshDio.post<Map<String, dynamic>>(
        '/visitor/auth/refresh',
        data: {'refresh_token': current.refreshToken},
        options: Options(extra: {skipAuth: true}),
      );
      final next = AuthTokens.fromJson(
        response.data!['auth'] as Map<String, dynamic>,
      );
      await tokens.save(next);
      return next;
    } on DioException catch (e) {
      final status = e.response?.statusCode;
      if (status == 401 || status == 403) {
        await _expire();
      }
      // Network error: keep the tokens, the app works offline with cached data.
      return null;
    }
  }

  Future<void> _expire() async {
    await tokens.clear();
    onSessionExpired?.call();
  }
}
