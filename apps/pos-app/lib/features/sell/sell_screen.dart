import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:go_router/go_router.dart';
import 'package:material_ui/material_ui.dart';

import '../../core/catalog.dart';
import '../../core/pos_controller.dart';
import '../../shared/widgets.dart';

/// Verkopen: category chips, a grid of big product tiles (one tap = one more), the cart with
/// the amount to pay, and one button to check out. A sale is: tap products → Afrekenen → scan.
class SellScreen extends ConsumerStatefulWidget {
  const SellScreen({super.key});

  @override
  ConsumerState<SellScreen> createState() => _SellScreenState();
}

const _all = '*';
const _other = '-';

class _SellScreenState extends ConsumerState<SellScreen> {
  String _category = _all;

  @override
  Widget build(BuildContext context) {
    final state = ref.watch(posControllerProvider);
    final catalog = state.catalog;
    return Scaffold(
      appBar: AppBar(
        title: const TerminalHeader(),
        actions: [
          Center(
            child: Padding(
              padding: const EdgeInsets.only(right: 4),
              child: Text(state.staff?.name ?? '', key: const Key('staff-name')),
            ),
          ),
          PopupMenuButton<String>(
            key: const Key('menu'),
            icon: const Icon(Icons.more_vert, size: 30),
            onSelected: (v) => switch (v) {
              'history' => context.push('/history'),
              'lock' => ref.read(posControllerProvider.notifier).lock(),
              'signout' => ref.read(posControllerProvider.notifier).signOut(),
              'device' => context.push('/device'),
              _ => null,
            },
            itemBuilder: (_) => const [
              PopupMenuItem(
                value: 'history',
                child: ListTile(leading: Icon(Icons.receipt_long), title: Text('Transactiehistoriek')),
              ),
              PopupMenuItem(
                value: 'lock',
                child: ListTile(leading: Icon(Icons.lock), title: Text('Vergrendelen')),
              ),
              PopupMenuItem(
                value: 'signout',
                child: ListTile(leading: Icon(Icons.logout), title: Text('Afmelden')),
              ),
              PopupMenuItem(
                value: 'device',
                child: ListTile(leading: Icon(Icons.info_outline), title: Text('Toestel')),
              ),
            ],
          ),
        ],
      ),
      body: Column(
        children: [
          const LinkBanner(),
          Expanded(
            child: catalog == null
                ? const Center(child: Text('Catalogus laden…'))
                : LayoutBuilder(
                    builder: (context, c) {
                      final wide = c.maxWidth >= 720;
                      final products = _ProductArea(catalog: catalog, category: _category, onCategory: (v) => setState(() => _category = v));
                      if (wide) {
                        return Row(
                          children: [
                            Expanded(child: products),
                            const VerticalDivider(width: 1),
                            SizedBox(width: c.maxWidth >= 1000 ? 380 : 320, child: const _CartPanel()),
                          ],
                        );
                      }
                      return Column(
                        children: [
                          Expanded(child: products),
                          const _CartBar(),
                        ],
                      );
                    },
                  ),
          ),
        ],
      ),
    );
  }
}

class _ProductArea extends ConsumerWidget {
  const _ProductArea({required this.catalog, required this.category, required this.onCategory});

  final Catalog catalog;
  final String category;
  final ValueChanged<String> onCategory;

  @override
  Widget build(BuildContext context, WidgetRef ref) {
    final cart = ref.watch(posControllerProvider.select((s) => s.cart));
    final hasOther = catalog.products.any((p) => p.category == null);
    final chips = [(_all, 'Alles'), for (final c in catalog.categories) (c.uuid, c.name), if (hasOther && catalog.categories.isNotEmpty) (_other, 'Overige')];
    final products = catalog.products.where((p) => category == _all || (category == _other ? p.category == null : p.category == category)).toList();
    return Column(
      children: [
        if (chips.length > 1)
          SizedBox(
            height: 72,
            child: ListView(
              scrollDirection: Axis.horizontal,
              padding: const EdgeInsets.symmetric(horizontal: 12, vertical: 10),
              children: [
                for (final (id, name) in chips)
                  Padding(
                    padding: const EdgeInsets.only(right: 8),
                    child: ChoiceChip(
                      key: Key('category-$id'),
                      label: Text(name, style: const TextStyle(fontSize: 18)),
                      padding: const EdgeInsets.symmetric(horizontal: 12, vertical: 8),
                      selected: category == id,
                      onSelected: (_) => onCategory(id),
                    ),
                  ),
              ],
            ),
          ),
        Expanded(
          child: products.isEmpty
              ? const Center(child: Text('Geen producten'))
              : GridView.builder(
                  padding: const EdgeInsets.all(12),
                  gridDelegate: const SliverGridDelegateWithMaxCrossAxisExtent(
                    maxCrossAxisExtent: 200,
                    mainAxisExtent: 128,
                    mainAxisSpacing: 10,
                    crossAxisSpacing: 10,
                  ),
                  itemCount: products.length,
                  itemBuilder: (context, i) => _ProductTile(product: products[i], qty: cart.quantities[products[i].product] ?? 0),
                ),
        ),
      ],
    );
  }
}

class _ProductTile extends ConsumerWidget {
  const _ProductTile({required this.product, required this.qty});

  final Product product;
  final int qty;

  @override
  Widget build(BuildContext context, WidgetRef ref) {
    final scheme = Theme.of(context).colorScheme;
    final pos = ref.read(posControllerProvider.notifier);
    return Semantics(
      button: true,
      label: '${product.name}, ${money(product.each)}${qty > 0 ? ', $qty in mandje' : ''}',
      child: Material(
        color: qty > 0 ? scheme.primaryContainer : scheme.surfaceContainerHighest,
        borderRadius: BorderRadius.circular(16),
        child: InkWell(
          key: Key('product-${product.product}'),
          borderRadius: BorderRadius.circular(16),
          onTap: () => pos.add(product.product),
          onLongPress: qty > 0 ? () => pos.add(product.product, -1) : null,
          child: Stack(
            children: [
              Padding(
                padding: const EdgeInsets.all(14),
                child: Column(
                  crossAxisAlignment: CrossAxisAlignment.start,
                  children: [
                    Expanded(
                      child: Text(
                        product.name,
                        maxLines: 3,
                        overflow: TextOverflow.ellipsis,
                        style: const TextStyle(fontSize: 19, fontWeight: FontWeight.w700),
                      ),
                    ),
                    Text(money(product.each), style: const TextStyle(fontSize: 18)),
                    if (product.deposit > 0) Text('incl. ${money(product.deposit)} statiegeld', style: TextStyle(fontSize: 12, color: scheme.onSurfaceVariant)),
                  ],
                ),
              ),
              if (qty > 0)
                Positioned(
                  right: 8,
                  top: 8,
                  child: CircleAvatar(
                    radius: 18,
                    backgroundColor: scheme.primary,
                    child: Text(
                      '$qty',
                      style: TextStyle(color: scheme.onPrimary, fontWeight: FontWeight.w800),
                    ),
                  ),
                ),
            ],
          ),
        ),
      ),
    );
  }
}

class _CheckoutButton extends ConsumerWidget {
  const _CheckoutButton();

  @override
  Widget build(BuildContext context, WidgetRef ref) {
    final state = ref.watch(posControllerProvider);
    final total = state.catalog == null ? 0 : state.cart.total(state.catalog!);
    final blocked = !state.link.reachable || state.link.mode == 'locked';
    return FilledButton.icon(
      key: const Key('checkout'),
      style: FilledButton.styleFrom(minimumSize: const Size.fromHeight(76)),
      onPressed: state.cart.isEmpty || blocked ? null : () => context.push('/pay'),
      icon: const Icon(Icons.qr_code_scanner, size: 30),
      label: Text('Afrekenen  ${money(total)}', key: const Key('cart-total'), style: const TextStyle(fontSize: 24)),
    );
  }
}

class _CartLines extends ConsumerWidget {
  const _CartLines();

  @override
  Widget build(BuildContext context, WidgetRef ref) {
    final state = ref.watch(posControllerProvider);
    final catalog = state.catalog!;
    final pos = ref.read(posControllerProvider.notifier);
    if (state.cart.isEmpty) return const Center(child: Text('Tik op een product om het toe te voegen', textAlign: TextAlign.center));
    return ListView(
      children: [
        for (final e in state.cart.quantities.entries)
          if (catalog.byId(e.key) case final p?)
            ListTile(
              key: Key('cart-line-${p.product}'),
              title: Text(p.name, style: const TextStyle(fontSize: 18)),
              subtitle: Text('${e.value} × ${money(p.each)} = ${money(e.value * p.each)}'),
              trailing: Row(
                mainAxisSize: MainAxisSize.min,
                children: [
                  IconButton.filledTonal(iconSize: 28, onPressed: () => pos.add(p.product, -1), icon: const Icon(Icons.remove), tooltip: 'Eén minder'),
                  const SizedBox(width: 6),
                  IconButton.filledTonal(iconSize: 28, onPressed: () => pos.add(p.product), icon: const Icon(Icons.add), tooltip: 'Eén meer'),
                ],
              ),
            ),
      ],
    );
  }
}

class _CartPanel extends ConsumerWidget {
  const _CartPanel();

  @override
  Widget build(BuildContext context, WidgetRef ref) {
    final cart = ref.watch(posControllerProvider.select((s) => s.cart));
    return Column(
      children: [
        ListTile(
          title: Text('Mandje (${cart.count})', style: Theme.of(context).textTheme.titleLarge),
          trailing: cart.isEmpty
              ? null
              : TextButton(key: const Key('cart-clear'), onPressed: () => ref.read(posControllerProvider.notifier).clearCart(), child: const Text('Leegmaken')),
        ),
        const Divider(height: 1),
        const Expanded(child: _CartLines()),
        const Padding(padding: EdgeInsets.all(12), child: _CheckoutButton()),
      ],
    );
  }
}

/// Phones: a summary bar; tap it for the cart lines.
class _CartBar extends ConsumerWidget {
  const _CartBar();

  @override
  Widget build(BuildContext context, WidgetRef ref) {
    final cart = ref.watch(posControllerProvider.select((s) => s.cart));
    return Material(
      elevation: 8,
      child: SafeArea(
        top: false,
        child: Padding(
          padding: const EdgeInsets.all(12),
          child: Row(
            children: [
              OutlinedButton.icon(
                key: const Key('cart-open'),
                onPressed: cart.isEmpty
                    ? null
                    : () => showModalBottomSheet<void>(
                        context: context,
                        isScrollControlled: true,
                        builder: (_) => FractionallySizedBox(heightFactor: 0.7, child: const _CartPanel()),
                      ),
                icon: const Icon(Icons.shopping_basket),
                label: Text('${cart.count}', key: const Key('cart-count')),
              ),
              const SizedBox(width: 12),
              const Expanded(child: _CheckoutButton()),
            ],
          ),
        ),
      ),
    );
  }
}
