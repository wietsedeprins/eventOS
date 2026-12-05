import 'package:intl/intl.dart';

/// Amounts are integers in cents everywhere; only formatted for display.
String formatMoney(int cents, String currency, {bool signed = false}) {
  final format = NumberFormat.simpleCurrency(locale: 'nl_BE', name: currency);
  final text = format.format(cents.abs() / 100);
  if (!signed || cents == 0) return cents < 0 ? '-$text' : text;
  return cents > 0 ? '+$text' : '-$text';
}

String formatDateTime(DateTime value) =>
    DateFormat('d MMM y, HH:mm', 'nl').format(value.toLocal());

String formatDate(DateTime value) =>
    DateFormat('EEE d MMM y', 'nl').format(value.toLocal());
