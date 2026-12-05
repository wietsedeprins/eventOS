import 'package:material_ui/material_ui.dart';

/// Colors of the selected event's organizer (white-label level 1).
class Brand {
  const Brand({
    required this.primary,
    required this.accent,
    this.name,
    this.logoUrl,
  });

  static const Brand eventos = Brand(
    primary: Color(0xFF4F46E5),
    accent: Color(0xFF0EA5E9),
    name: 'EventOS',
  );

  factory Brand.fromJson(Map<String, dynamic> json) => Brand(
    primary: parseHexColor(json['primary_color'] as String?) ?? eventos.primary,
    accent: parseHexColor(json['accent_color'] as String?) ?? eventos.accent,
    name: json['display_name'] as String?,
    logoUrl: json['logo_url'] as String?,
  );

  final Color primary;
  final Color accent;
  final String? name;
  final String? logoUrl;
}

/// Parses `#RRGGBB`; anything else returns null (the server only allows this format).
Color? parseHexColor(String? hex) {
  if (hex == null) return null;
  final match = RegExp(r'^#([0-9a-fA-F]{6})$').firstMatch(hex.trim());
  if (match == null) return null;
  return Color(0xFF000000 | int.parse(match.group(1)!, radix: 16));
}

ThemeData buildTheme(Brand brand, Brightness brightness) {
  final scheme = ColorScheme.fromSeed(
    seedColor: brand.primary,
    brightness: brightness,
    primary: brightness == Brightness.light ? brand.primary : null,
    secondary: brightness == Brightness.light ? brand.accent : null,
  );
  return ThemeData(
    colorScheme: scheme,
    useMaterial3: true,
    inputDecorationTheme: const InputDecorationTheme(
      border: OutlineInputBorder(),
    ),
    cardTheme: const CardThemeData(margin: EdgeInsets.zero),
  );
}
