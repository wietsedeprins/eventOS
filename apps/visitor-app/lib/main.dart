import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:intl/date_symbol_data_local.dart';
import 'package:material_ui/material_ui.dart';

import 'app.dart';
import 'core/providers.dart';
import 'core/storage/local_database.dart';

Future<void> main() async {
  WidgetsFlutterBinding.ensureInitialized();
  await initializeDateFormatting('nl');
  final database = await LocalDatabase.open();

  runApp(
    ProviderScope(
      overrides: [
        localDatabaseProvider.overrideWithValue(database),
        ...sessionOverrides(),
      ],
      child: const EventOSApp(),
    ),
  );
}
