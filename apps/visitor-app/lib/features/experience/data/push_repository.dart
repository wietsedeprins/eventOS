import 'package:dio/dio.dart';

import '../../../core/api/api_exception.dart';
import '../../../core/api/auth_interceptor.dart';
import '../../../core/storage/secure_store.dart';

/// Notification preferences for one event.
class NotificationPrefs {
  const NotificationPrefs({this.news = true, this.programChanges = true});

  final bool news;
  final bool programChanges;

  NotificationPrefs copyWith({bool? news, bool? programChanges}) =>
      NotificationPrefs(
        news: news ?? this.news,
        programChanges: programChanges ?? this.programChanges,
      );
}

/// Anonymous push registration of this installation: no account needed. The server
/// gives an id and a secret, kept in secure storage; the secret authenticates every
/// later call. The server only knows the token, the language and, per followed event,
/// the notification choices and favorite performances (to warn about changes).
class PushRepository {
  PushRepository({required this.dio, required this.store});

  static const idKey = 'push.device_id';
  static const secretKey = 'push.device_secret';
  static const tokenKey = 'push.token';
  static const localeKey = 'push.locale';

  final Dio dio;
  final SecureStore store;

  Options get _public => Options(extra: {AuthInterceptor.skipAuth: true});

  Future<({String id, String secret})> _device({
    required String token,
    required String platform,
    required String locale,
    required String appVersion,
  }) async {
    final id = await store.read(idKey);
    final secret = await store.read(secretKey);
    if (id != null && secret != null) {
      if (await store.read(tokenKey) == token &&
          await store.read(localeKey) == locale) {
        return (id: id, secret: secret);
      }
      try {
        await dio.patch<void>(
          '/public/push-devices/$id',
          data: {
            'token': token,
            'locale': locale,
            'platform': platform,
            'app_version': appVersion,
          },
          options: _public.copyWith(headers: {'X-Device-Secret': secret}),
        );
        await store.write(tokenKey, token);
        await store.write(localeKey, locale);
        return (id: id, secret: secret);
      } on DioException catch (e) {
        if (ApiException.fromDio(e).status != 404) rethrow;
        // The server forgot this installation: register again.
      }
    }
    final response = await dio.post<Map<String, dynamic>>(
      '/public/push-devices',
      data: {
        'platform': platform,
        'token': token,
        'locale': locale,
        'app_version': appVersion,
      },
      options: _public,
    );
    final data = (response.data!['data'] as Map).cast<String, dynamic>();
    final device = (id: data['id'] as String, secret: data['secret'] as String);
    await store.write(idKey, device.id);
    await store.write(secretKey, device.secret);
    await store.write(tokenKey, token);
    await store.write(localeKey, locale);
    return device;
  }

  /// Sends the token, language, notification choices and favorites of one event.
  Future<void> syncEvent({
    required String eventId,
    required String token,
    required String platform,
    required String locale,
    required String appVersion,
    required NotificationPrefs prefs,
    required Set<String> favorites,
  }) async {
    final device = await _device(
      token: token,
      platform: platform,
      locale: locale,
      appVersion: appVersion,
    );
    await dio.put<void>(
      '/public/push-devices/${device.id}/subscriptions/$eventId',
      data: {
        'news': prefs.news,
        'program_changes': prefs.programChanges,
        'favorites': favorites.toList(),
      },
      options: _public.copyWith(headers: {'X-Device-Secret': device.secret}),
    );
  }

  /// Stops notifications for an event (e.g. when the visitor switches events).
  Future<void> unfollow(String eventId) async {
    final id = await store.read(idKey);
    final secret = await store.read(secretKey);
    if (id == null || secret == null) return;
    await dio.delete<void>(
      '/public/push-devices/$id/subscriptions/$eventId',
      options: _public.copyWith(headers: {'X-Device-Secret': secret}),
    );
  }
}
