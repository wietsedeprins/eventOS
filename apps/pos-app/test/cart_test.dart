import 'package:eventos_pos/core/catalog.dart';
import 'package:flutter_test/flutter_test.dart';

void main() {
  final catalog = Catalog.fromJson({
    'event': {'uuid': 'e', 'name': 'Zomerklanken'},
    'point_of_sale': {'uuid': 'p', 'name': 'Hoofdbar'},
    'terminal': {'uuid': 't', 'name': 'Terminal 1'},
    'device': {'uuid': 'd', 'name': 'Kassa 1'},
    'currency': 'EUR',
    'categories': [
      {'uuid': 'c1', 'name': 'Bieren'},
    ],
    'products': [
      {'product': 'beer', 'name': 'Pils 25cl', 'category': 'c1', 'price': 'pr1', 'unit': 300, 'vat': '21', 'deposit': 50},
      {'product': 'water', 'name': 'Water', 'category': null, 'price': 'pr2', 'unit': 200, 'vat': '6', 'deposit': 0},
    ],
  });

  test('amount = price + deposit per piece; lines carry what the Local Server checks', () {
    final cart = Cart().add('beer').add('beer').add('water');
    expect(cart.count, 3);
    expect(cart.total(catalog), 2 * 350 + 200);
    final lines = cart.lines(catalog);
    expect(lines.map((l) => (l.product, l.qty, l.unit, l.deposit, l.price, l.vat)), [('beer', 2, 300, 50, 'pr1', '21'), ('water', 1, 200, 0, 'pr2', '6')]);
  });

  test('removing to zero drops the line; quantities are capped', () {
    var cart = Cart().add('beer').add('beer', -1);
    expect(cart.isEmpty, isTrue);
    cart = Cart().add('beer', 500);
    expect(cart.quantities['beer'], 99);
  });

  test('a product that left the catalog is not charged', () {
    final cart = Cart({'gone': 3, 'water': 1});
    expect(cart.total(catalog), 200);
    expect(cart.lines(catalog).single.product, 'water');
  });

  test('the cart survives as JSON (crash recovery)', () {
    final cart = Cart().add('beer', 2);
    expect(Cart.fromJson(cart.toJson()).quantities, {'beer': 2});
  });

  test('money in Belgian notation', () {
    String plain(String s) => s.replaceAll('\u00a0', ' ');
    expect(plain(money(350)), '€ 3,50');
    expect(plain(money(123456)), '€ 1.234,56');
  });
}
