import 'package:dio/dio.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';

import '../features/auth/data/auth_repository.dart';
import '../features/auth/data/token_store.dart';
import 'api/api_client.dart';
import 'config/app_config.dart';
import 'storage/local_database.dart';
import 'storage/secure_store.dart';

/// Overridden in main() (and in tests) once the database is open.
final localDatabaseProvider = Provider<LocalDatabase>(
  (ref) => throw UnimplementedError('LocalDatabase not initialised'),
);

final appConfigProvider = Provider<AppConfig>(
  (ref) => AppConfig.fromEnvironment,
);

final secureStoreProvider = Provider<SecureStore>(
  (ref) => FlutterSecureStore(),
);

final tokenStoreProvider = Provider<TokenStore>(
  (ref) => TokenStore(ref.watch(secureStoreProvider)),
);

/// Called by the auth interceptor when the session can no longer be refreshed.
final sessionExpiredProvider = Provider<void Function()>((ref) => () {});

final dioProvider = Provider<Dio>(
  (ref) => createApiClient(
    config: ref.watch(appConfigProvider),
    tokens: ref.watch(tokenStoreProvider),
    onSessionExpired: () => ref.read(sessionExpiredProvider)(),
  ),
);

final authRepositoryProvider = Provider<AuthRepository>(
  (ref) => AuthRepository(
    dio: ref.watch(dioProvider),
    tokens: ref.watch(tokenStoreProvider),
    appVersion: ref.watch(appConfigProvider).appVersion,
  ),
);
