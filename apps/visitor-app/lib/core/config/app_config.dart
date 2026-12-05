/// Build-time configuration, passed with `--dart-define`.
///
/// ```
/// flutter run --dart-define=API_BASE_URL=https://api.eventos.example/api/v1
/// ```
class AppConfig {
  const AppConfig({required this.apiBaseUrl, this.appVersion = '0.1.0'});

  /// Default: the Laravel dev server as seen from the Android emulator.
  static const AppConfig fromEnvironment = AppConfig(
    apiBaseUrl: String.fromEnvironment(
      'API_BASE_URL',
      defaultValue: 'http://10.0.2.2:8000/api/v1',
    ),
    appVersion: String.fromEnvironment('APP_VERSION', defaultValue: '0.1.0'),
  );

  final String apiBaseUrl;
  final String appVersion;
}
