/// Receipt arithmetic in integer cents — identical to Pos/Support/SaleCalculator.php.
/// Prices include VAT; VAT per line = total × rate / (100 + rate), rounded half to even;
/// deposits carry no VAT.
class SaleLine {
  SaleLine({required this.quantity, required this.unitPrice, required this.vatRate, this.deposit = 0});
  final int quantity;
  final int unitPrice;
  final String vatRate;
  final int deposit;
}

class SaleTotals {
  SaleTotals(this.amount, this.net, this.vat, this.deposit);
  final int amount;
  final int net;
  final int vat;
  final int deposit;
}

class SaleCalculator {
  static SaleTotals compute(List<SaleLine> lines) {
    var net = 0, vat = 0, deposit = 0;
    for (final line in lines) {
      final total = line.quantity * line.unitPrice;
      final lineVat = vatFor(total, line.vatRate);
      net += total - lineVat;
      vat += lineVat;
      deposit += line.quantity * line.deposit;
    }
    return SaleTotals(net + vat + deposit, net, vat, deposit);
  }

  static int vatFor(int gross, String rate) => roundHalfEven(gross * int.parse(rate), 100 + int.parse(rate));

  static int roundHalfEven(int numerator, int denominator) {
    var quotient = numerator ~/ denominator;
    final remainder = numerator - quotient * denominator;
    final twice = 2 * remainder;
    if (twice > denominator || (twice == denominator && quotient % 2 != 0)) quotient++;
    return quotient;
  }
}
