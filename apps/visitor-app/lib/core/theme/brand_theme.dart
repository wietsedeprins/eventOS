import 'package:material_ui/material_ui.dart';

/// Branding of the selected event's organizer: colours, logo, typography and
/// welcome screen (docs/WHITE-LABEL.md).
class Brand {
  const Brand({
    required this.primary,
    required this.accent,
    this.name,
    this.logoUrl,
    this.fontFamily,
    this.headingFontFamily,
    this.welcomeTitle = const {},
    this.welcomeText = const {},
    this.welcomeImageUrl,
  });

  static const Brand eventos = Brand(
    primary: Color(0xFF4F46E5),
    accent: Color(0xFF0EA5E9),
    name: 'EventOS',
  );

  factory Brand.fromJson(Map<String, dynamic> json) {
    final typography = (json['typography'] as Map?)?.cast<String, dynamic>();
    final welcome = (json['welcome'] as Map?)?.cast<String, dynamic>();
    return Brand(
      primary:
          parseHexColor(json['primary_color'] as String?) ?? eventos.primary,
      accent: parseHexColor(json['accent_color'] as String?) ?? eventos.accent,
      name: json['display_name'] as String?,
      logoUrl: json['logo_url'] as String?,
      fontFamily: typography?['font_family'] as String?,
      headingFontFamily: typography?['heading_font_family'] as String?,
      welcomeTitle: _translations(welcome?['title']),
      welcomeText: _translations(welcome?['text']),
      welcomeImageUrl: welcome?['image_url'] as String?,
    );
  }

  final Color primary;
  final Color accent;
  final String? name;
  final String? logoUrl;

  /// Font keys from the curated list (Typography.php); applied only when the
  /// font is bundled into this build.
  final String? fontFamily;
  final String? headingFontFamily;
  final Map<String, String> welcomeTitle;
  final Map<String, String> welcomeText;
  final String? welcomeImageUrl;

  bool get hasWelcome => welcomeTitle.isNotEmpty || welcomeText.isNotEmpty;

  /// A text in [language], else Dutch, else any.
  static String? pick(Map<String, String> texts, String language) =>
      texts[language] ?? texts['nl'] ?? texts.values.firstOrNull;

  Brand copyWith({String? name}) => Brand(
    primary: primary,
    accent: accent,
    name: name ?? this.name,
    logoUrl: logoUrl,
    fontFamily: fontFamily,
    headingFontFamily: headingFontFamily,
    welcomeTitle: welcomeTitle,
    welcomeText: welcomeText,
    welcomeImageUrl: welcomeImageUrl,
  );
}

Map<String, String> _translations(Object? value) => value is Map
    ? {
        for (final e in value.entries)
          if (e.value is String && (e.value as String).isNotEmpty)
            e.key.toString(): e.value as String,
      }
    : const {};

/// Flutter font family names of the curated fonts, as declared in pubspec.yaml
/// by tools/apply_brand.dart when a branded build bundles them.
const fontFamilies = {
  'inter': 'Inter',
  'roboto': 'Roboto',
  'open_sans': 'OpenSans',
  'lato': 'Lato',
  'montserrat': 'Montserrat',
  'poppins': 'Poppins',
  'merriweather': 'Merriweather',
  'playfair_display': 'PlayfairDisplay',
};

/// The font to use for [key], or null (system font) when it is not bundled.
String? resolveFont(String? key, Set<String> bundled) =>
    key != null && bundled.contains(key) ? fontFamilies[key] : null;

/// Parses `#RRGGBB`; anything else returns null (the server only allows this format).
Color? parseHexColor(String? hex) {
  if (hex == null) return null;
  final match = RegExp(r'^#([0-9a-fA-F]{6})$').firstMatch(hex.trim());
  if (match == null) return null;
  return Color(0xFF000000 | int.parse(match.group(1)!, radix: 16));
}

ThemeData buildTheme(
  Brand brand,
  Brightness brightness, {
  Set<String> bundledFonts = const {},
}) {
  final body = resolveFont(brand.fontFamily, bundledFonts);
  final heading = resolveFont(
    brand.headingFontFamily ?? brand.fontFamily,
    bundledFonts,
  );
  final scheme = ColorScheme.fromSeed(
    seedColor: brand.primary,
    brightness: brightness,
    primary: brightness == Brightness.light ? brand.primary : null,
    secondary: brightness == Brightness.light ? brand.accent : null,
  );
  final base = ThemeData(brightness: brightness, useMaterial3: true);
  final text = base.textTheme.apply(fontFamily: body);
  return ThemeData(
    colorScheme: scheme,
    useMaterial3: true,
    fontFamily: body,
    textTheme: heading == null
        ? text
        : text.copyWith(
            displayLarge: text.displayLarge?.copyWith(fontFamily: heading),
            displayMedium: text.displayMedium?.copyWith(fontFamily: heading),
            displaySmall: text.displaySmall?.copyWith(fontFamily: heading),
            headlineLarge: text.headlineLarge?.copyWith(fontFamily: heading),
            headlineMedium: text.headlineMedium?.copyWith(fontFamily: heading),
            headlineSmall: text.headlineSmall?.copyWith(fontFamily: heading),
            titleLarge: text.titleLarge?.copyWith(fontFamily: heading),
          ),
    inputDecorationTheme: const InputDecorationTheme(
      border: OutlineInputBorder(),
    ),
    cardTheme: const CardThemeData(margin: EdgeInsets.zero),
  );
}
