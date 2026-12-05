<?php

declare(strict_types=1);

namespace EventOS\Modules\Pos\Http\Controllers;

use EventOS\Modules\Catalog\Models\Product;
use EventOS\Modules\Catalog\Models\ProductPrice;
use EventOS\Modules\Events\Models\Event;
use EventOS\Modules\Identity\Models\User;
use EventOS\Modules\Pos\Actions\BuildCart;
use EventOS\Modules\Pos\Actions\RecordSale;
use EventOS\Modules\Pos\Http\Resources\SaleResource;
use EventOS\Modules\Pos\Http\Resources\TerminalResource;
use EventOS\Modules\Pos\Models\Sale;
use EventOS\Modules\Pos\Models\Terminal;
use EventOS\Modules\Pos\PosAccess;
use EventOS\Modules\Tenancy\Models\Organization;
use EventOS\Modules\Wallet\Http\Controllers\Organizer\EventWalletController;
use EventOS\Modules\Wallet\Qr\QrCodeVerifier;
use EventOS\Shared\Http\IdempotencyKey;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Validation\ValidationException;

/**
 * The cash register API: what a staff member's terminal app talks to. Everything is scoped
 * to a terminal the user may work (PosAccess); prices are always computed by the server.
 */
final class PosController
{
    public function __construct(private readonly PosAccess $access) {}

    /** Terminals the current user may sell on, with their point of sale. */
    public function terminals(Request $request, Organization $organization, Event $event): AnonymousResourceCollection
    {
        return TerminalResource::collection(
            $this->access->terminalsFor($this->user($request), $event)->with('pointOfSale')->orderBy('point_of_sale_id')->orderBy('name')->get()
        );
    }

    /** The product grid of a terminal: active products of its point of sale with the price that applies there. */
    public function catalog(Request $request, Organization $organization, Event $event, string $terminal): JsonResponse
    {
        $model = $this->terminal($request, $event, $terminal);
        $pos = $model->pointOfSale;

        $products = $pos->products()->with('category')
            ->where('products.is_active', true)
            ->orderBy('point_of_sale_products.sort_order')->orderBy('products.name')
            ->get()
            ->filter(fn (Product $p) => $p->category === null || $p->category->is_active);

        $prices = ProductPrice::query()->whereIn('product_id', $products->pluck('id'))->whereNull('valid_until')
            ->where(fn ($q) => $q->whereNull('point_of_sale_id')->orWhere('point_of_sale_id', $pos->id))
            ->get()->sortBy(fn (ProductPrice $p) => $p->point_of_sale_id === null ? 1 : 0)->unique('product_id')->keyBy('product_id');

        $items = $products->filter(fn (Product $p) => $prices->has($p->id))->values()->map(fn (Product $p) => [
            'id' => $p->uuid,
            'name' => $p->name,
            'description' => $p->description,
            'category' => $p->category !== null ? ['id' => $p->category->uuid, 'name' => $p->category->name, 'sort_order' => $p->category->sort_order] : null,
            'price' => $prices[$p->id]->amount,
            'price_id' => $prices[$p->id]->uuid,
            'vat_rate' => $p->vat_rate,
            'deposit' => $p->deposit_amount,
        ]);

        return response()->json(['data' => [
            'terminal' => TerminalResource::make($model->load('pointOfSale')),
            'currency' => $event->currency,
            'products' => $items,
        ]]);
    }

    /** Price a cart without charging anything (the basket screen). */
    public function cart(Request $request, Organization $organization, Event $event, string $terminal, BuildCart $cart): JsonResponse
    {
        $model = $this->terminal($request, $event, $terminal);
        $data = $request->validate($this->cartRules());
        $result = $cart($model, $data['items']);

        return response()->json(['data' => [
            'terminal' => $model->uuid,
            'currency' => $event->currency,
            'lines' => array_map(fn (array $l) => [
                'product' => $l['product']->uuid,
                'description' => $l['description'],
                'quantity' => $l['quantity'],
                'unit_price' => $l['unit_price'],
                'vat_rate' => $l['vat_rate'],
                'deposit' => $l['deposit'],
                'line_total' => $l['line_total'],
                'vat_amount' => $l['vat_amount'],
            ], $result['lines']),
            'amount' => $result['amount'],
            'net_amount' => $result['net'],
            'vat_amount' => $result['vat'],
            'deposit_amount' => $result['deposit'],
        ]]);
    }

    /**
     * Check out: pay the cart with a wallet (uuid or QR). Requires an Idempotency-Key; the
     * response is the payment confirmation / receipt. 201 = new sale, 200 = replay.
     */
    public function checkout(Request $request, Organization $organization, Event $event, string $terminal, RecordSale $record, QrCodeVerifier $verifier): JsonResponse
    {
        $model = $this->terminal($request, $event, $terminal);
        $key = IdempotencyKey::from($request);
        $data = $request->validate($this->cartRules() + [
            'wallet' => ['required_without:qr', 'nullable', 'uuid'],
            'qr' => ['required_without:wallet', 'nullable', 'string', 'max:200'],
            'expected_total' => ['nullable', 'integer', 'min:0'],
        ]);

        $wallet = isset($data['wallet'])
            ? EventWalletController::find($event, $data['wallet'])
            : ($verifier->resolve((string) $data['qr']) ?? throw ValidationException::withMessages(['qr' => 'Onbekende of verlopen QR-code.']));
        if ($wallet->event_id !== $event->id) {
            throw ValidationException::withMessages(['qr' => 'Deze wallet hoort niet bij dit evenement.']);
        }

        $result = $record($model, $wallet, $data['items'], $key, $this->user($request), isset($data['expected_total']) ? (int) $data['expected_total'] : null);

        return response()->json(
            ['data' => SaleResource::make($result['sale']->load(SaleController::RELATIONS))],
            $result['created'] ? 201 : 200,
            $result['created'] ? [] : ['Idempotent-Replayed' => 'true'],
        );
    }

    /** Sales history of the terminal (newest first). */
    public function sales(Request $request, Organization $organization, Event $event, string $terminal): AnonymousResourceCollection
    {
        $model = $this->terminal($request, $event, $terminal);
        $data = $request->validate([
            'limit' => ['nullable', 'integer', 'min:1', 'max:200'],
            'mine' => ['nullable', 'boolean'],
        ]);

        $sales = Sale::query()->with(SaleController::RELATIONS)
            ->where('terminal_id', $model->id)
            ->when($request->boolean('mine'), fn ($q) => $q->where('user_id', $this->user($request)->id))
            ->orderByDesc('id')
            ->cursorPaginate((int) ($data['limit'] ?? 50));

        $totals = Sale::query()->where('terminal_id', $model->id)
            ->when($request->boolean('mine'), fn ($q) => $q->where('user_id', $this->user($request)->id))
            ->selectRaw('COUNT(*) AS count, COALESCE(SUM(amount - refunded_amount), 0) AS net')
            ->first();

        return SaleResource::collection($sales)->additional(['meta' => [
            'terminal' => $model->uuid,
            'totals' => ['count' => (int) $totals?->getAttribute('count'), 'net' => (int) $totals?->getAttribute('net')],
        ]]);
    }

    /** @return array<string, list<string>> */
    private function cartRules(): array
    {
        return [
            'items' => ['required', 'array', 'min:1', 'max:'.BuildCart::MAX_LINES],
            'items.*.product' => ['required', 'uuid'],
            'items.*.quantity' => ['required', 'integer', 'min:1', 'max:'.BuildCart::MAX_QUANTITY],
        ];
    }

    private function terminal(Request $request, Event $event, string $uuid): Terminal
    {
        /** @var Terminal $terminal */
        $terminal = Terminal::query()->with('pointOfSale')->where('event_id', $event->id)->where('uuid', $uuid)->firstOrFail();
        abort_unless($this->access->canUseTerminal($this->user($request), $terminal), 403, 'Je bent niet toegewezen aan deze terminal.');

        return $terminal;
    }

    private function user(Request $request): User
    {
        /** @var User */
        return $request->user();
    }
}
