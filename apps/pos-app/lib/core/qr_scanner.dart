import 'dart:async';

import 'package:material_ui/material_ui.dart';
import 'package:mobile_scanner/mobile_scanner.dart';

/// Where scanned codes come from. The app uses the camera ([CameraQrSource]); tests and
/// external hand scanners (keyboard wedge) can feed codes through [ManualQrSource].
abstract class QrSource {
  /// The viewfinder (or a placeholder) that reports every code it reads to [onCode].
  Widget build(BuildContext context, void Function(String code) onCode);
}

class CameraQrSource implements QrSource {
  @override
  Widget build(BuildContext context, void Function(String code) onCode) => _CameraView(onCode: onCode);
}

class _CameraView extends StatefulWidget {
  const _CameraView({required this.onCode});
  final void Function(String code) onCode;

  @override
  State<_CameraView> createState() => _CameraViewState();
}

class _CameraViewState extends State<_CameraView> {
  final _controller = MobileScannerController(formats: const [BarcodeFormat.qrCode], detectionSpeed: DetectionSpeed.noDuplicates);

  @override
  void dispose() {
    _controller.dispose();
    super.dispose();
  }

  @override
  Widget build(BuildContext context) => MobileScanner(
    controller: _controller,
    onDetect: (capture) {
      for (final code in capture.barcodes) {
        final value = code.rawValue;
        if (value != null && value.isNotEmpty) {
          widget.onCode(value);
          return;
        }
      }
    },
    errorBuilder: (context, error) => Center(
      child: Padding(
        padding: const EdgeInsets.all(24),
        child: Text(
          error.errorCode == MobileScannerErrorCode.permissionDenied ? 'Geef de app toegang tot de camera om QR-codes te scannen.' : 'Camera niet beschikbaar.',
          textAlign: TextAlign.center,
          style: const TextStyle(color: Colors.white, fontSize: 18),
        ),
      ),
    ),
  );
}

/// Codes pushed in by code: integration tests, or a Bluetooth/USB hand scanner.
class ManualQrSource implements QrSource {
  final _codes = StreamController<String>.broadcast();

  void scan(String code) => _codes.add(code);

  @override
  Widget build(BuildContext context, void Function(String code) onCode) => _ManualView(stream: _codes.stream, onCode: onCode);
}

class _ManualView extends StatefulWidget {
  const _ManualView({required this.stream, required this.onCode});
  final Stream<String> stream;
  final void Function(String code) onCode;

  @override
  State<_ManualView> createState() => _ManualViewState();
}

class _ManualViewState extends State<_ManualView> {
  late final StreamSubscription<String> _sub = widget.stream.listen(widget.onCode);

  @override
  void initState() {
    super.initState();
    _sub;
  }

  @override
  void dispose() {
    _sub.cancel();
    super.dispose();
  }

  @override
  Widget build(BuildContext context) => const ColoredBox(
    color: Colors.black,
    child: Center(child: Icon(Icons.qr_code_scanner, size: 120, color: Colors.white54)),
  );
}
