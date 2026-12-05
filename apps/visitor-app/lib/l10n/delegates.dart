import 'package:flutter/widgets.dart';
import 'package:material_ui/material_ui.dart' show GlobalMaterialLocalizations;

import 'generated/app_localizations.dart';

/// The app's own texts plus the Material, Cupertino and widgets translations of
/// `material_ui` (the generated list points at `flutter_localizations`, whose
/// MaterialLocalizations type is not the one material_ui's widgets look up).
const appLocalizationsDelegates = <LocalizationsDelegate<dynamic>>[
  AppLocalizations.delegate,
  ...GlobalMaterialLocalizations.delegates,
];
