/// Build-time configuration, passed with `--dart-define` (or `--dart-define-from-file`).
///
/// ```
/// flutter run --dart-define=API_BASE_URL=https://api.eventos.example/api/v1
/// ```
///
/// The same code builds the central EventOS app and every branded app
/// (docs/BRANDED-APPS.md). A branded build gets its brand from
/// `tools/apply_brand.dart`, which writes `brand/dart_defines.json`:
///
/// ```
/// flutter build ipa --dart-define-from-file=brand/dart_defines.json
/// ```
class AppConfig {
  const AppConfig({
    required this.apiBaseUrl,
    this.appVersion = '0.1.0',
    this.brandKey = '',
    this.lockedOrganizationId = '',
    this.lockedEventId = '',
    this.appName = '',
    this.brandPrimary = '',
    this.brandAccent = '',
    this.bundledFonts = '',
  });

  /// Default: the Laravel dev server as seen from the Android emulator.
  static const AppConfig fromEnvironment = AppConfig(
    apiBaseUrl: String.fromEnvironment(
      'API_BASE_URL',
      defaultValue: 'http://10.0.2.2:8000/api/v1',
    ),
    appVersion: String.fromEnvironment('APP_VERSION', defaultValue: '0.1.0'),
    brandKey: String.fromEnvironment('BRAND_KEY'),
    lockedOrganizationId: String.fromEnvironment('BRAND_ORGANIZATION'),
    lockedEventId: String.fromEnvironment('BRAND_EVENT'),
    appName: String.fromEnvironment('BRAND_APP_NAME'),
    brandPrimary: String.fromEnvironment('BRAND_PRIMARY'),
    brandAccent: String.fromEnvironment('BRAND_ACCENT'),
    bundledFonts: String.fromEnvironment('BRAND_FONTS'),
  );

  final String apiBaseUrl;
  final String appVersion;

  /// Branded apps only: the app's key (`GET /public/apps/{key}/config`).
  final String brandKey;

  /// Branded apps only: the organization (and optionally the event) the app is locked to.
  final String lockedOrganizationId;
  final String lockedEventId;

  /// Branded apps only: name and colours known at build time (shown before the
  /// first sync, and offline).
  final String appName;
  final String brandPrimary;
  final String brandAccent;

  /// Comma-separated font keys bundled into this build (`BRAND_FONTS=montserrat`).
  /// The central app bundles none and uses the system font.
  final String bundledFonts;

  bool get isBranded => brandKey.isNotEmpty;
  bool get isOrganizationLocked => lockedOrganizationId.isNotEmpty;
  bool get isEventLocked => lockedEventId.isNotEmpty;
  Set<String> get fonts => bundledFonts
      .split(',')
      .map((f) => f.trim())
      .where((f) => f.isNotEmpty)
      .toSet();
}
