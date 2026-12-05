import 'dart:convert';

import 'package:dio/dio.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:material_ui/material_ui.dart';

import '../../core/api/auth_interceptor.dart';
import '../../core/config/app_config.dart';
import '../../core/providers.dart';
import '../../core/storage/local_database.dart';
import '../../core/theme/brand_theme.dart';

/// Central EventOS app or a branded app (docs/BRANDED-APPS.md).
///
/// Central: the visitor picks any public event; the brand follows the event.
/// Branded: the app is locked to one organization (or one event); its brand is
/// known at build time and refreshed from `GET /public/apps/{key}/config`, so a
/// suspended app can be switched off without a store release.
class BrandedAppConfig {
  const BrandedAppConfig({
    required this.key,
    required this.appName,
    required this.available,
    required this.brand,
    this.message,
    this.organizationId,
    this.eventId,
  });

  factory BrandedAppConfig.fromJson(Map<String, dynamic> json) {
    final lock = (json['lock'] as Map?)?.cast<String, dynamic>() ?? const {};
    final organization = (lock['organization'] as Map?)
        ?.cast<String, dynamic>();
    final event = (lock['event'] as Map?)?.cast<String, dynamic>();
    return BrandedAppConfig(
      key: json['key'] as String,
      appName: json['app_name'] as String,
      available: json['available'] as bool? ?? true,
      message: json['message'] as String?,
      brand: Brand.fromJson(
        (json['branding'] as Map?)?.cast<String, dynamic>() ?? const {},
      ),
      organizationId: organization?['id'] as String?,
      eventId: event?['id'] as String?,
    );
  }

  /// What the build itself knows (before the first sync, or offline).
  factory BrandedAppConfig.fromBuild(AppConfig config) => BrandedAppConfig(
    key: config.brandKey,
    appName: config.appName.isEmpty ? 'EventOS' : config.appName,
    available: true,
    brand: Brand(
      primary: parseHexColor(config.brandPrimary) ?? Brand.eventos.primary,
      accent: parseHexColor(config.brandAccent) ?? Brand.eventos.accent,
      name: config.appName.isEmpty ? null : config.appName,
    ),
    organizationId: config.lockedOrganizationId,
    eventId: config.isEventLocked ? config.lockedEventId : null,
  );

  final String key;
  final String appName;
  final bool available;
  final String? message;
  final Brand brand;
  final String? organizationId;
  final String? eventId;
}

class BrandedAppRepository {
  BrandedAppRepository({required this.dio, required this.db});

  static const cacheKey = 'branded_app_config';

  final Dio dio;
  final LocalDatabase db;

  /// The latest runtime configuration; the cached one when offline.
  /// A 404 means the app is no longer served (retired): treated as unavailable.
  Future<BrandedAppConfig?> fetch(String key) async {
    try {
      final response = await dio.get<Map<String, dynamic>>(
        '/public/apps/$key/config',
        options: Options(extra: {AuthInterceptor.skipAuth: true}),
      );
      final data = response.data!['data'] as Map<String, dynamic>;
      await db.setMeta(cacheKey, jsonEncode(data));
      return BrandedAppConfig.fromJson(data);
    } on DioException catch (e) {
      if (e.response?.statusCode == 404) {
        return BrandedAppConfig(
          key: key,
          appName: '',
          available: false,
          brand: Brand.eventos,
          message: 'Deze app is niet langer beschikbaar.',
        );
      }
      final cached = await db.getMeta(cacheKey);
      return cached == null
          ? null
          : BrandedAppConfig.fromJson(
              jsonDecode(cached) as Map<String, dynamic>,
            );
    }
  }
}

final brandedAppRepositoryProvider = Provider<BrandedAppRepository>(
  (ref) => BrandedAppRepository(
    dio: ref.watch(dioProvider),
    db: ref.watch(localDatabaseProvider),
  ),
);

/// Null in the central app. In a branded app: the build-time configuration
/// first, then the server's (which may switch the app off).
final brandedAppProvider = FutureProvider<BrandedAppConfig?>((ref) async {
  final config = ref.watch(appConfigProvider);
  if (!config.isBranded) return null;
  return await ref.watch(brandedAppRepositoryProvider).fetch(config.brandKey) ??
      BrandedAppConfig.fromBuild(config);
});

/// The brand of the app itself, before any event is selected: EventOS in the
/// central app, the customer's brand in a branded app.
final appDefaultBrandProvider = Provider<Brand>((ref) {
  final config = ref.watch(appConfigProvider);
  if (!config.isBranded) return Brand.eventos;
  return ref.watch(brandedAppProvider).value?.brand ??
      BrandedAppConfig.fromBuild(config).brand;
});

/// Shown instead of the app when the operator suspended or retired a branded app.
class AppUnavailablePage extends StatelessWidget {
  const AppUnavailablePage({super.key, required this.message});

  final String message;

  @override
  Widget build(BuildContext context) => Scaffold(
    body: SafeArea(
      child: Center(
        child: Padding(
          padding: const EdgeInsets.all(32),
          child: Column(
            mainAxisSize: MainAxisSize.min,
            children: [
              const Icon(Icons.pause_circle_outline, size: 56),
              const SizedBox(height: 16),
              Text(
                message,
                textAlign: TextAlign.center,
                style: Theme.of(context).textTheme.titleMedium,
              ),
            ],
          ),
        ),
      ),
    ),
  );
}
