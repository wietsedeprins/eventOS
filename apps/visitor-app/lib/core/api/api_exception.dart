import 'package:dio/dio.dart';

/// Error from the EventOS API (RFC 9457 problem details) or the network.
class ApiException implements Exception {
  const ApiException({
    required this.message,
    this.status,
    this.code,
    this.fieldErrors = const {},
  });

  factory ApiException.fromDio(DioException error) {
    final response = error.response;
    if (response == null) {
      return const ApiException(
        message: 'Geen verbinding met de server.',
        code: 'network_error',
      );
    }
    final data = response.data;
    if (data is Map<String, dynamic>) {
      final errors = <String, String>{};
      final raw = data['errors'];
      if (raw is Map) {
        raw.forEach((key, value) {
          if (value is List && value.isNotEmpty) {
            errors[key.toString()] = value.first.toString();
          }
        });
      }
      return ApiException(
        message:
            (data['detail'] ??
                    data['title'] ??
                    data['message'] ??
                    'Er ging iets mis.')
                .toString(),
        status: response.statusCode,
        code: data['code']?.toString(),
        fieldErrors: errors,
      );
    }
    return ApiException(
      message: 'Er ging iets mis (${response.statusCode}).',
      status: response.statusCode,
    );
  }

  final String message;
  final int? status;
  final String? code;
  final Map<String, String> fieldErrors;

  /// No response at all: the app should fall back to locally stored data.
  bool get isNetworkError => code == 'network_error';

  bool get isUnauthenticated => status == 401;

  @override
  String toString() => 'ApiException($status, $code): $message';
}
