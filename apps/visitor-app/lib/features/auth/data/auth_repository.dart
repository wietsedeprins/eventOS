import 'package:dio/dio.dart';
import 'package:flutter/foundation.dart';

import '../../../core/api/api_exception.dart';
import '../../../core/api/auth_interceptor.dart';
import '../domain/auth_tokens.dart';
import '../domain/visitor.dart';
import 'token_store.dart';

/// Visitor authentication against /visitor/auth/* and the profile endpoints.
class AuthRepository {
  AuthRepository({
    required this.dio,
    required this.tokens,
    this.appVersion = '0.1.0',
    TargetPlatform? platform,
  }) : _platform = platform ?? defaultTargetPlatform;

  final Dio dio;
  final TokenStore tokens;
  final String appVersion;
  final TargetPlatform _platform;

  Map<String, dynamic> get _device => {
    'name': switch (_platform) {
      TargetPlatform.iOS => 'iPhone',
      TargetPlatform.android => 'Android-toestel',
      _ => 'Toestel',
    },
    'platform': switch (_platform) {
      TargetPlatform.iOS => 'ios',
      TargetPlatform.android => 'android',
      _ => 'other',
    },
    'app_version': appVersion,
  };

  Options get _public => Options(extra: {AuthInterceptor.skipAuth: true});

  Future<Visitor> login({required String email, required String password}) =>
      _signIn('/visitor/auth/login', {
        'email': email.trim(),
        'password': password,
      });

  Future<Visitor> register({
    required String name,
    required String email,
    required String password,
    required bool acceptTerms,
    String locale = 'nl',
  }) => _signIn('/visitor/auth/register', {
    'name': name.trim(),
    'email': email.trim(),
    'password': password,
    'password_confirmation': password,
    'locale': locale,
    'accept_terms': acceptTerms,
  });

  Future<Visitor> _signIn(String path, Map<String, dynamic> body) async {
    final data = await _call(
      () => dio.post<Map<String, dynamic>>(
        path,
        data: {...body, 'device': _device},
        options: _public,
      ),
    );
    final visitor = Visitor.fromJson(data['data'] as Map<String, dynamic>);
    await tokens.save(
      AuthTokens.fromJson(data['auth'] as Map<String, dynamic>),
    );
    await tokens.saveVisitor(visitor);
    return visitor;
  }

  /// Signs this device out on the server (best effort) and always clears local tokens.
  Future<void> logout() async {
    try {
      if (await tokens.read() != null) {
        await dio.post<void>('/visitor/auth/logout');
      }
    } on DioException {
      // Offline: the device can also be signed out later from another device.
    } finally {
      await tokens.clear();
    }
  }

  Future<void> forgotPassword(String email) => _call(
    () => dio.post<Map<String, dynamic>>(
      '/visitor/auth/forgot-password',
      data: {'email': email.trim()},
      options: _public,
    ),
  );

  Future<void> resetPassword({
    required String email,
    required String token,
    required String password,
  }) => _call(
    () => dio.post<Map<String, dynamic>>(
      '/visitor/auth/reset-password',
      data: {
        'email': email.trim(),
        'token': token.trim(),
        'password': password,
        'password_confirmation': password,
      },
      options: _public,
    ),
  );

  /// The signed-in visitor from the server, or from secure storage when offline.
  Future<Visitor?> currentVisitor() async {
    if (await tokens.read() == null) return null;
    try {
      final data = await _call(
        () => dio.get<Map<String, dynamic>>('/visitor/me'),
      );
      final visitor = Visitor.fromJson(data['data'] as Map<String, dynamic>);
      await tokens.saveVisitor(visitor);
      return visitor;
    } on ApiException catch (e) {
      if (e.isNetworkError) return tokens.readVisitor();
      if (e.isUnauthenticated) {
        await tokens.clear();
        return null;
      }
      rethrow;
    }
  }

  Future<Visitor> updateProfile({String? name, String? locale}) async {
    final data = await _call(
      () => dio.patch<Map<String, dynamic>>(
        '/visitor/me',
        data: {'name': ?name?.trim(), 'locale': ?locale},
      ),
    );
    final visitor = Visitor.fromJson(data['data'] as Map<String, dynamic>);
    await tokens.saveVisitor(visitor);
    return visitor;
  }

  Future<void> changePassword({
    required String current,
    required String password,
  }) => _call(
    () => dio.put<Map<String, dynamic>>(
      '/visitor/me/password',
      data: {
        'current_password': current,
        'password': password,
        'password_confirmation': password,
      },
    ),
  );

  Future<List<VisitorDeviceInfo>> devices() async {
    final data = await _call(
      () => dio.get<Map<String, dynamic>>('/visitor/me/devices'),
    );
    return (data['data'] as List)
        .map((e) => VisitorDeviceInfo.fromJson(e as Map<String, dynamic>))
        .toList();
  }

  Future<void> revokeDevice(String id) =>
      _call(() => dio.delete<void>('/visitor/me/devices/$id'));

  /// Everything the platform holds about this visitor (GDPR art. 15 and 20), as returned by
  /// the server: profile, devices, consents, wallets with their transactions and refunds.
  Future<Map<String, dynamic>> exportData() =>
      _call(() => dio.get<Map<String, dynamic>>('/visitor/me/export'));

  /// Erases the account (GDPR art. 17). The server refuses while money is still owed
  /// (`wallet_balance_remaining`) or when the password is wrong (`invalid_password`); only
  /// after success are the local tokens removed.
  Future<void> deleteAccount(String password) async {
    await _call(
      () => dio.delete<void>('/visitor/me', data: {'password': password}),
    );
    await tokens.clear();
  }

  Future<Map<String, dynamic>> _call(
    Future<Response<dynamic>> Function() request,
  ) async {
    try {
      final response = await request();
      final data = response.data;
      return data is Map<String, dynamic> ? data : const {};
    } on DioException catch (e) {
      throw ApiException.fromDio(e);
    }
  }
}
