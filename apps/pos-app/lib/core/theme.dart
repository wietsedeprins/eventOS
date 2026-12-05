import 'package:material_ui/material_ui.dart';

const brand = Color(0xFF4F46E5);
const approvedColor = Color(0xFF15803D);
const declinedColor = Color(0xFFB91C1C);
const warningColor = Color(0xFFB45309);

/// Large touch targets everywhere: a cashier works fast, standing, often with wet hands.
ThemeData posTheme() {
  final scheme = ColorScheme.fromSeed(seedColor: brand, primary: brand);
  const big = Size(64, 64);
  final shape = RoundedRectangleBorder(borderRadius: BorderRadius.circular(14));
  return ThemeData(
    colorScheme: scheme,
    useMaterial3: true,
    visualDensity: VisualDensity.standard,
    materialTapTargetSize: MaterialTapTargetSize.padded,
    filledButtonTheme: FilledButtonThemeData(
      style: FilledButton.styleFrom(
        minimumSize: big,
        shape: shape,
        textStyle: const TextStyle(fontSize: 20, fontWeight: FontWeight.w600),
      ),
    ),
    outlinedButtonTheme: OutlinedButtonThemeData(
      style: OutlinedButton.styleFrom(
        minimumSize: big,
        shape: shape,
        textStyle: const TextStyle(fontSize: 18, fontWeight: FontWeight.w600),
      ),
    ),
    textButtonTheme: TextButtonThemeData(
      style: TextButton.styleFrom(minimumSize: const Size(56, 56), textStyle: const TextStyle(fontSize: 18)),
    ),
    inputDecorationTheme: const InputDecorationTheme(border: OutlineInputBorder()),
    listTileTheme: const ListTileThemeData(minVerticalPadding: 14),
  );
}
