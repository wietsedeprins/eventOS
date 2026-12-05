import 'package:flutter_riverpod/flutter_riverpod.dart';

import '../../../core/api/api_exception.dart';
import '../data/qr_repository.dart';
import '../domain/qr_credential.dart';

class QrState {
  const QrState({this.credential, this.checkedOnline = false});

  /// Local secret; null = no usable code on this device.
  final QrCredential? credential;

  /// Whether the server confirmed the status during this session.
  final bool checkedOnline;
}

/// Personal QR code of one wallet on this device.
class QrController extends AsyncNotifier<QrState> {
  QrController(this.walletId);

  final String walletId;

  QrRepository get _repo => ref.read(qrRepositoryProvider);

  @override
  Future<QrState> build() async {
    final local = await _repo.credential(walletId);
    try {
      final server = await _repo.status(walletId);
      if (local != null && (server == null || server.id != local.mediumId)) {
        // Blocked or renewed from another device: this secret no longer works.
        await _repo.forget(walletId);
        return const QrState(checkedOnline: true);
      }
      return QrState(credential: local, checkedOnline: true);
    } on ApiException catch (e) {
      if (!e.isNetworkError) rethrow;
      // Offline: the code can still be shown; it is generated locally.
      return QrState(credential: local);
    }
  }

  /// Issue a new code, or renew the current one (the old one stops working).
  Future<void> issue() async {
    final credential = await _repo.issue(walletId);
    state = AsyncData(QrState(credential: credential, checkedOnline: true));
  }

  /// Block the code (lost phone / suspected misuse).
  Future<void> block({String reason = 'lost'}) async {
    await _repo.block(walletId, reason: reason);
    state = const AsyncData(QrState(checkedOnline: true));
  }
}

final qrControllerProvider = AsyncNotifierProvider.autoDispose
    .family<QrController, QrState, String>(QrController.new);
