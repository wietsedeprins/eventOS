// Turns the central EventOS visitor app into one branded app (docs/BRANDED-APPS.md).
//
//   dart run tools/apply_brand.dart brands/<key>/manifest.json [--icon path.png]
//       [--fonts-dir dir] [--check]
//
// Reads a build manifest (Platform Admin → Branded apps → Manifest, stored under
// brands/<key>/manifest.json) and changes the working copy for that one build:
//  - brand/dart_defines.json   → --dart-define-from-file (key, lock, name, colours, fonts)
//  - brand/icon.png + brand/launcher_icons.yaml (flutter_launcher_icons config)
//  - Android applicationId and label, iOS bundle id and display name
//  - deep-link scheme eventos-<key> (added next to the shared `eventos` scheme)
//  - the brand's fonts, when --fonts-dir holds <Family>-Regular.ttf (and -Bold.ttf):
//    added to pubspec.yaml and announced in BRAND_FONTS. A font without files is left
//    out, so the app falls back to the system font rather than to a missing family.
//
// It only rewrites files of this checkout; CI runs it on a fresh checkout per brand.
// The manifest holds public data only: signing keys and store credentials stay in CI secrets.
// --check validates the manifest and changes nothing.
import 'dart:convert';
import 'dart:io';

final _key = RegExp(r'^[a-z][a-z0-9]{1,39}$'); // as the backend generates it
final _bundleId = RegExp(r'^[a-zA-Z][a-zA-Z0-9-]*(\.[a-zA-Z][a-zA-Z0-9-]*)+$');
final _androidId = RegExp(r'^[a-z][a-z0-9_]*(\.[a-z][a-z0-9_]*)+$');
final _hex = RegExp(r'^#[0-9a-fA-F]{6}$');
// Same keys and family names as lib/core/theme/brand_theme.dart (fontFamilies).
const _fontFamilies = {
  'inter': 'Inter',
  'roboto': 'Roboto',
  'open_sans': 'OpenSans',
  'lato': 'Lato',
  'montserrat': 'Montserrat',
  'poppins': 'Poppins',
  'merriweather': 'Merriweather',
  'playfair_display': 'PlayfairDisplay',
};

Future<void> main(List<String> args) async {
  final positional = args.where((a) => !a.startsWith('--')).toList();
  if (positional.isEmpty) {
    _fail(
      'usage: dart run tools/apply_brand.dart <manifest.json> [--icon file] [--check]',
    );
  }
  final iconIndex = args.indexOf('--icon');
  final iconPath = iconIndex >= 0 && iconIndex + 1 < args.length
      ? args[iconIndex + 1]
      : null;
  final fontsIndex = args.indexOf('--fonts-dir');
  final fontsDir = fontsIndex >= 0 && fontsIndex + 1 < args.length
      ? args[fontsIndex + 1]
      : null;
  final manifest = BrandManifest.parse(
    jsonDecode(File(positional.first).readAsStringSync())
        as Map<String, dynamic>,
  );
  stdout.writeln('Brand ${manifest.key}: ${manifest.appName}');
  if (args.contains('--check')) return;

  Directory('brand/fonts').createSync(recursive: true);
  final bundled = <String>{};
  final pubspecFonts = StringBuffer();
  for (final font in manifest.fonts) {
    final family = _fontFamilies[font]!;
    final regular = File('${fontsDir ?? '-'}/$family-Regular.ttf');
    if (fontsDir == null || !regular.existsSync()) {
      stdout.writeln('font $font: no files, system font is used');
      continue;
    }
    regular.copySync('brand/fonts/$family-Regular.ttf');
    pubspecFonts.write(
      '    - family: $family\n      fonts:\n'
      '        - asset: brand/fonts/$family-Regular.ttf\n',
    );
    final bold = File('$fontsDir/$family-Bold.ttf');
    if (bold.existsSync()) {
      bold.copySync('brand/fonts/$family-Bold.ttf');
      pubspecFonts.write(
        '        - asset: brand/fonts/$family-Bold.ttf\n'
        '          weight: 700\n',
      );
    }
    bundled.add(font);
  }
  if (bundled.isNotEmpty) {
    _replace(
      'pubspec.yaml',
      RegExp(r'\n  uses-material-design: true\n'),
      '\n  uses-material-design: true\n  fonts:\n$pubspecFonts',
    );
  }
  File('brand/dart_defines.json').writeAsStringSync(
    const JsonEncoder.withIndent('  ').convert(manifest.dartDefines(bundled)),
  );

  final icon = File('brand/icon.png');
  if (iconPath != null) {
    File(iconPath).copySync(icon.path);
  } else if (manifest.iconUrl != null) {
    await _download(manifest.iconUrl!, icon);
  } else {
    _fail('no app icon: give --icon or set one in Platform Admin');
  }
  File('brand/launcher_icons.yaml').writeAsStringSync(manifest.launcherIcons());

  _replace(
    'android/app/build.gradle.kts',
    RegExp(r'applicationId = "[^"]+"'),
    'applicationId = "${manifest.androidApplicationId}"',
  );
  _replace(
    'android/app/src/main/AndroidManifest.xml',
    RegExp(r'android:label="[^"]*"'),
    'android:label="${_xml(manifest.appName)}"',
  );
  _replace(
    'android/app/src/main/AndroidManifest.xml',
    RegExp(r'(\s*)<data android:scheme="eventos" android:host="app"/>'),
    r'$1<data android:scheme="eventos" android:host="app"/>'
        '\$1<data android:scheme="${manifest.deepLinkScheme}" android:host="app"/>',
    group: true,
  );
  // Only the app target: RunnerTests keeps its own id.
  _replace(
    'ios/Runner.xcodeproj/project.pbxproj',
    RegExp(r'PRODUCT_BUNDLE_IDENTIFIER = app\.eventos\.eventosVisitor;'),
    'PRODUCT_BUNDLE_IDENTIFIER = ${manifest.iosBundleId};',
    all: true,
  );
  _replace(
    'ios/Runner/Info.plist',
    RegExp(r'(<key>CFBundleDisplayName</key>\s*<string>)[^<]*(</string>)'),
    '\$1${_xml(manifest.appName)}\$2',
    group: true,
  );
  _replace(
    'ios/Runner/Info.plist',
    RegExp(r'(\s*)<string>eventos</string>'),
    r'$1<string>eventos</string>'
        '\$1<string>${manifest.deepLinkScheme}</string>',
    group: true,
  );
  stdout.writeln(
    'iOS ${manifest.iosBundleId} build ${manifest.iosBuild}, '
    'Android ${manifest.androidApplicationId} build ${manifest.androidBuild}',
  );
}

class BrandManifest {
  BrandManifest._(this.json);

  factory BrandManifest.parse(Map<String, dynamic> json) {
    if (json['format'] != 1) {
      _fail('unsupported manifest format ${json['format']}');
    }
    final m = BrandManifest._(json);
    if (!_key.hasMatch(m.key)) {
      _fail('invalid key ${m.key}');
    }
    if (m.appName.trim().isEmpty || m.appName.length > 30) {
      _fail('app_name must be 1-30 characters');
    }
    if (!_bundleId.hasMatch(m.iosBundleId)) {
      _fail('invalid iOS bundle id ${m.iosBundleId}');
    }
    if (!_androidId.hasMatch(m.androidApplicationId)) {
      _fail('invalid Android application id ${m.androidApplicationId}');
    }
    if (m.organizationId.isEmpty) {
      _fail('manifest has no organization lock');
    }
    for (final colour in [m.primary, m.accent]) {
      if (colour != null && !_hex.hasMatch(colour)) {
        _fail('invalid colour $colour');
      }
    }
    if (!m.apiBaseUrl.startsWith('https://')) {
      _fail('api_base_url must be https');
    }
    return m;
  }

  final Map<String, dynamic> json;

  Map<String, dynamic> get _branding =>
      (json['branding'] as Map?)?.cast<String, dynamic>() ?? const {};
  Map<String, dynamic> get _lock =>
      (json['lock'] as Map?)?.cast<String, dynamic>() ?? const {};
  Map<String, dynamic> _platform(String p) =>
      (json[p] as Map?)?.cast<String, dynamic>() ?? const {};

  String get key => json['key'] as String? ?? '';
  String get appName => json['app_name'] as String? ?? '';
  String get iosBundleId => _platform('ios')['bundle_id'] as String? ?? '';
  String get androidApplicationId =>
      _platform('android')['application_id'] as String? ?? '';
  int get iosBuild => _platform('ios')['next_build_number'] as int? ?? 1;
  int get androidBuild =>
      _platform('android')['next_build_number'] as int? ?? 1;
  String get organizationId =>
      ((_lock['organization'] as Map?)?['id'] as String?) ?? '';
  String get eventId => ((_lock['event'] as Map?)?['id'] as String?) ?? '';
  String? get primary => _branding['primary_color'] as String?;
  String? get accent => _branding['accent_color'] as String?;
  String? get iconUrl => json['icon_url'] as String?;
  String get splashColor =>
      json['splash_color'] as String? ?? primary ?? '#4F46E5';
  String get apiBaseUrl => json['api_base_url'] as String? ?? '';
  String get deepLinkScheme => 'eventos-$key';

  /// Only fonts the app knows; the rest falls back to the system font.
  Set<String> get fonts {
    final typography =
        (_branding['typography'] as Map?)?.cast<String, dynamic>() ?? const {};
    return {
      typography['font_family'],
      typography['heading_font_family'],
    }.whereType<String>().where(_fontFamilies.containsKey).toSet();
  }

  Map<String, String> dartDefines(Set<String> bundledFonts) => {
    'API_BASE_URL': apiBaseUrl,
    'BRAND_KEY': key,
    'BRAND_ORGANIZATION': organizationId,
    'BRAND_EVENT': eventId,
    'BRAND_APP_NAME': appName,
    'BRAND_PRIMARY': primary ?? '',
    'BRAND_ACCENT': accent ?? '',
    'BRAND_FONTS': bundledFonts.join(','),
  };

  String launcherIcons() =>
      '''
# Generated by tools/apply_brand.dart for $key; do not edit.
flutter_launcher_icons:
  image_path: "brand/icon.png"
  android: true
  ios: true
  remove_alpha_ios: true
  adaptive_icon_background: "$splashColor"
  adaptive_icon_foreground: "brand/icon.png"
''';
}

Future<void> _download(String url, File to) async {
  final uri = Uri.parse(url);
  if (uri.scheme != 'https') {
    _fail('icon_url must be https');
  }
  final client = HttpClient();
  try {
    final response = await (await client.getUrl(uri)).close();
    if (response.statusCode != 200) {
      _fail('icon download failed: HTTP ${response.statusCode}');
    }
    await response.pipe(to.openWrite());
  } finally {
    client.close();
  }
}

void _replace(
  String path,
  RegExp pattern,
  String replacement, {
  bool all = false,
  bool group = false,
}) {
  final file = File(path);
  final source = file.readAsStringSync();
  if (!pattern.hasMatch(source)) {
    _fail('$path: pattern ${pattern.pattern} not found');
  }
  String apply(Match m) => group
      ? replacement.replaceAllMapped(
          RegExp(r'\$(\d)'),
          (g) => m.group(int.parse(g.group(1)!)) ?? '',
        )
      : replacement;
  file.writeAsStringSync(
    all
        ? source.replaceAllMapped(pattern, apply)
        : source.replaceFirstMapped(pattern, apply),
  );
}

String _xml(String value) => value
    .replaceAll('&', '&amp;')
    .replaceAll('<', '&lt;')
    .replaceAll('>', '&gt;')
    .replaceAll('"', '&quot;');

Never _fail(String message) {
  stderr.writeln('apply_brand: $message');
  exit(1);
}
