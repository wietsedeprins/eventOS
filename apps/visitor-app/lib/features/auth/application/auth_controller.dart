import 'package:flutter_riverpod/flutter_riverpod.dart';

import '../../../core/providers.dart';
import '../../qr/data/qr_repository.dart';
import '../domain/visitor.dart';

/// The signed-in visitor (null = signed out). Drives the router redirects.
class AuthController extends AsyncNotifier<Visitor?> {
  @override
  Future<Visitor?> build() => ref.read(authRepositoryProvider).currentVisitor();

  Future<void> login(String email, String password) async {
    final visitor = await ref
        .read(authRepositoryProvider)
        .login(email: email, password: password);
    state = AsyncData(visitor);
  }

  Future<void> register({
    required String name,
    required String email,
    required String password,
    required bool acceptTerms,
  }) async {
    final visitor = await ref
        .read(authRepositoryProvider)
        .register(
          name: name,
          email: email,
          password: password,
          acceptTerms: acceptTerms,
        );
    state = AsyncData(visitor);
  }

  Future<void> updateProfile({String? name, String? locale}) async {
    state = AsyncData(
      await ref
          .read(authRepositoryProvider)
          .updateProfile(name: name, locale: locale),
    );
  }

  /// Signs out and removes everything personal from this device: tokens, QR secrets,
  /// cached wallets. Public event information stays.
  Future<void> logout() async {
    await ref.read(authRepositoryProvider).logout();
    await _clearLocalData();
    state = const AsyncData(null);
  }

  /// Erases the account on the server, then everything personal on this device.
  Future<void> deleteAccount(String password) async {
    await ref.read(authRepositoryProvider).deleteAccount(password);
    await _clearLocalData();
    state = const AsyncData(null);
  }

  /// The server refused to refresh the session (e.g. device signed out remotely).
  Future<void> sessionExpired() async {
    await _clearLocalData();
    state = const AsyncData(null);
  }

  Future<void> _clearLocalData() async {
    await ref.read(qrRepositoryProvider).clearAll();
    await ref.read(localDatabaseProvider).clearPersonalData();
  }
}

final authControllerProvider = AsyncNotifierProvider<AuthController, Visitor?>(
  AuthController.new,
);
