import 'package:eventos_offline/eventos_offline.dart';
import 'package:intl/intl.dart';

final _euro = NumberFormat.currency(locale: 'nl_BE', symbol: '€', decimalDigits: 2);

/// Cents → "€ 3,50".
String money(int cents) => _euro.format(cents / 100);

class Product {
  Product({required this.product, required this.name, required this.price, required this.unit, required this.vat, required this.deposit, this.category});

  factory Product.fromJson(Map<String, dynamic> j) => Product(
    product: j['product'] as String,
    name: j['name'] as String,
    category: j['category'] as String?,
    price: j['price'] as String,
    unit: j['unit'] as int,
    vat: j['vat'] as String,
    deposit: (j['deposit'] as int?) ?? 0,
  );

  final String product;
  final String name;
  final String? category;
  final String price;
  final int unit;
  final String vat;
  final int deposit;

  /// What the customer pays per piece: price plus deposit.
  int get each => unit + deposit;
}

class Category {
  Category(this.uuid, this.name);
  final String uuid;
  final String name;
}

/// The local product catalog of this terminal, as the Local Server serves it from the signed
/// cloud configuration (cached on the device so the grid also shows while the LAN hiccups).
class Catalog {
  Catalog({
    required this.event,
    required this.pointOfSale,
    required this.terminal,
    required this.device,
    required this.currency,
    required this.categories,
    required this.products,
  });

  factory Catalog.fromJson(Map<String, dynamic> j) {
    String name(String key) => ((j[key] as Map?)?['name'] as String?) ?? '';
    return Catalog(
      event: name('event'),
      pointOfSale: name('point_of_sale'),
      terminal: name('terminal'),
      device: name('device'),
      currency: j['currency'] as String? ?? 'EUR',
      categories: [for (final c in (j['categories'] as List? ?? const []).cast<Map>()) Category(c['uuid'] as String, c['name'] as String)],
      products: [for (final p in (j['products'] as List? ?? const []).cast<Map<String, dynamic>>()) Product.fromJson(p)],
    );
  }

  final String event;
  final String pointOfSale;
  final String terminal;
  final String device;
  final String currency;
  final List<Category> categories;
  final List<Product> products;

  Product? byId(String product) => products.where((p) => p.product == product).firstOrNull;
}

/// The cart: product → quantity, in the order products were added.
class Cart {
  Cart([Map<String, int>? quantities]) : quantities = {...?quantities};

  final Map<String, int> quantities;

  bool get isEmpty => quantities.isEmpty;
  int get count => quantities.values.fold(0, (a, b) => a + b);

  Cart add(String product, [int n = 1]) {
    final next = Cart(quantities);
    final q = (next.quantities[product] ?? 0) + n;
    if (q <= 0) {
      next.quantities.remove(product);
    } else {
      next.quantities[product] = q > 99 ? 99 : q;
    }
    return next;
  }

  int total(Catalog catalog) => quantities.entries.fold(0, (sum, e) => sum + (catalog.byId(e.key)?.each ?? 0) * e.value);

  /// Payment lines for the protocol; products no longer in the catalog are left out.
  List<PaymentLine> lines(Catalog catalog) => [
    for (final e in quantities.entries)
      if (catalog.byId(e.key) case final p?) PaymentLine(product: p.product, price: p.price, qty: e.value, unit: p.unit, vat: p.vat, deposit: p.deposit),
  ];

  Map<String, dynamic> toJson() => quantities;
  factory Cart.fromJson(Map<String, dynamic> j) => Cart({for (final e in j.entries) e.key: e.value as int});
}
