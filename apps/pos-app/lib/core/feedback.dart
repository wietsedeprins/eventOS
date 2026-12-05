import 'package:audioplayers/audioplayers.dart';
import 'package:flutter/services.dart';

enum FeedbackKind { scanned, approved, declined }

/// Sound and haptics at the moments a cashier must notice without looking: a code was read,
/// the payment is approved, the payment is NOT approved.
abstract class PaymentFeedback {
  Future<void> play(FeedbackKind kind);
}

class DeviceFeedback implements PaymentFeedback {
  final AudioPlayer _player = AudioPlayer()..setReleaseMode(ReleaseMode.stop);

  @override
  Future<void> play(FeedbackKind kind) async {
    switch (kind) {
      case FeedbackKind.scanned:
        await HapticFeedback.selectionClick();
      case FeedbackKind.approved:
        await HapticFeedback.mediumImpact();
      case FeedbackKind.declined:
        await HapticFeedback.heavyImpact();
    }
    try {
      await _player.stop();
      await _player.play(AssetSource('sounds/${kind.name}.wav'), mode: PlayerMode.lowLatency);
    } on Object {
      // No audio output (muted, unavailable): the screen still shows the result.
      await SystemSound.play(kind == FeedbackKind.declined ? SystemSoundType.alert : SystemSoundType.click);
    }
  }
}

/// Records what would have been played (tests).
class RecordingFeedback implements PaymentFeedback {
  final List<FeedbackKind> played = [];

  @override
  Future<void> play(FeedbackKind kind) async => played.add(kind);
}
