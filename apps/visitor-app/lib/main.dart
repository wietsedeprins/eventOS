import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:intl/date_symbol_data_local.dart';
import 'package:material_ui/material_ui.dart';

import 'app.dart';
import 'core/providers.dart';
import 'core/storage/local_database.dart';
import 'features/experience/application/experience_providers.dart';
import 'features/experience/push/push_service.dart';

Future<void> main() async {
  WidgetsFlutterBinding.ensureInitialized();
  await initializeDateFormatting();
  final database = await LocalDatabase.open();
  final push = await FirebasePushService.create();

  runApp(
    ProviderScope(
      overrides: [
        localDatabaseProvider.overrideWithValue(database),
        pushServiceProvider.overrideWithValue(push),
        ...sessionOverrides(),
      ],
      child: const EventOSApp(),
    ),
  );
}
