<?php

declare(strict_types=1);

namespace EventOS\Modules\Catalog\Http\Controllers;

use EventOS\Modules\Audit\AuditLogger;
use EventOS\Modules\Catalog\Actions\SetProductPrice;
use EventOS\Modules\Catalog\Http\Resources\ProductPriceResource;
use EventOS\Modules\Catalog\Http\Resources\ProductResource;
use EventOS\Modules\Catalog\Models\Product;
use EventOS\Modules\Catalog\Models\ProductPrice;
use EventOS\Modules\Events\Models\Event;
use EventOS\Modules\Identity\Models\User;
use EventOS\Modules\Pos\Http\Controllers\PointOfSaleController;
use EventOS\Modules\Pos\Models\PointOfSale;
use EventOS\Modules\Tenancy\Models\Organization;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;

/**
 * Product management. The price is not a column of the product: it is set through
 * SetProductPrice (history + optional override per point of sale).
 */
final class ProductController
{
    private const RELATIONS = ['category', 'currentPrices.pointOfSale', 'pointsOfSale'];

    public function __construct(
        private readonly AuditLogger $audit,
        private readonly SetProductPrice $setPrice,
    ) {}

    public function index(Request $request, Organization $organization, Event $event): AnonymousResourceCollection
    {
        Gate::authorize('viewCatalog', $event);
        $data = $request->validate([
            'category' => ['nullable', 'uuid'],
            'point_of_sale' => ['nullable', 'uuid'],
            'active' => ['nullable', 'boolean'],
            'search' => ['nullable', 'string', 'max:80'],
        ]);

        $products = Product::query()->with(self::RELATIONS)
            ->where('event_id', $event->id)
            ->when($data['category'] ?? null, fn ($q, $c) => $q->whereHas('category', fn ($c2) => $c2->where('uuid', $c)))
            ->when($data['point_of_sale'] ?? null, fn ($q, $p) => $q->whereHas('pointsOfSale', fn ($p2) => $p2->where('points_of_sale.uuid', $p)))
            ->when(isset($data['active']), fn ($q) => $q->where('is_active', $request->boolean('active')))
            ->when($data['search'] ?? null, fn ($q, $s) => $q->where(fn ($w) => $w->where('name', 'like', '%'.addcslashes((string) $s, '%_\\').'%')->orWhere('sku', $s)))
            ->orderBy('sort_order')->orderBy('name')
            ->get();

        return ProductResource::collection($products);
    }

    public function store(Request $request, Organization $organization, Event $event): JsonResponse
    {
        Gate::authorize('manageCatalog', $event);
        $data = $request->validate($this->rules($event, null) + [
            'price' => ['required', 'integer', 'min:0', 'max:1000000'],
            'points_of_sale' => ['nullable', 'array', 'max:200'],
            'points_of_sale.*' => ['uuid'],
        ]);
        $user = $this->user($request);

        $product = DB::transaction(function () use ($event, $data, $user): Product {
            $product = Product::query()->create($this->attributes($event, $data));
            ($this->setPrice)($product, (int) $data['price'], null, $user);
            if (! empty($data['points_of_sale'])) {
                $product->pointsOfSale()->syncWithPivotValues($this->pointOfSaleIds($event, $data['points_of_sale']), ['organization_id' => $event->organization_id]);
            }

            return $product;
        });
        $this->audit->record('product.created', $product, ['name' => $product->name], null, $user);

        return response()->json(['data' => ProductResource::make($product->load(self::RELATIONS))], 201);
    }

    public function show(Organization $organization, Event $event, string $product): ProductResource
    {
        Gate::authorize('viewCatalog', $event);

        return ProductResource::make(self::find($event, $product)->load(self::RELATIONS));
    }

    public function update(Request $request, Organization $organization, Event $event, string $product): ProductResource
    {
        Gate::authorize('manageCatalog', $event);
        $model = self::find($event, $product);
        $rules = array_map(fn (array $r) => array_values(array_filter($r, fn ($x) => $x !== 'required')), $this->rules($event, $model));
        $data = $request->validate(array_map(fn (array $r) => ['sometimes', ...$r], $rules));

        $model->update($this->attributes($event, $data, partial: true));
        $this->audit->record('product.updated', $model, array_keys($data), null, $this->user($request));

        return ProductResource::make($model->load(self::RELATIONS));
    }

    public function activate(Request $request, Organization $organization, Event $event, string $product): ProductResource
    {
        return $this->setActive($request, $event, $product, true);
    }

    public function deactivate(Request $request, Organization $organization, Event $event, string $product): ProductResource
    {
        return $this->setActive($request, $event, $product, false);
    }

    /** Price history (newest first), default and overrides. */
    public function prices(Organization $organization, Event $event, string $product): AnonymousResourceCollection
    {
        Gate::authorize('viewCatalog', $event);
        $model = self::find($event, $product);

        return ProductPriceResource::collection(
            ProductPrice::query()->with('pointOfSale')->where('product_id', $model->id)->orderByDesc('valid_from')->orderByDesc('id')->get()
        );
    }

    /** Set a new default price, or an override for one point of sale. Takes effect immediately. */
    public function setPrice(Request $request, Organization $organization, Event $event, string $product): JsonResponse
    {
        Gate::authorize('manageCatalog', $event);
        $model = self::find($event, $product);
        $data = $request->validate([
            'amount' => ['required', 'integer', 'min:0', 'max:1000000'],
            'point_of_sale' => ['nullable', 'uuid'],
        ]);
        $pos = isset($data['point_of_sale']) ? PointOfSaleController::find($event, $data['point_of_sale']) : null;

        /** @var ProductPrice $price */
        $price = ($this->setPrice)($model, (int) $data['amount'], $pos, $this->user($request));

        return response()->json(['data' => ProductPriceResource::make($price->load('pointOfSale'))], 201);
    }

    /** Remove the price override of a point of sale (the default price applies again). */
    public function removePriceOverride(Request $request, Organization $organization, Event $event, string $product, string $pointOfSale): ProductResource
    {
        Gate::authorize('manageCatalog', $event);
        $model = self::find($event, $product);
        ($this->setPrice)($model, null, PointOfSaleController::find($event, $pointOfSale), $this->user($request));

        return ProductResource::make($model->load(self::RELATIONS));
    }

    public static function find(Event $event, string $uuid): Product
    {
        return Product::query()->where('event_id', $event->id)->where('uuid', $uuid)->firstOrFail();
    }

    private function setActive(Request $request, Event $event, string $product, bool $active): ProductResource
    {
        Gate::authorize('manageCatalog', $event);
        $model = self::find($event, $product);
        $model->update(['is_active' => $active]);
        $this->audit->record($active ? 'product.activated' : 'product.deactivated', $model, [], null, $this->user($request));

        return ProductResource::make($model->load(self::RELATIONS));
    }

    /** @return array<string, list<mixed>> */
    private function rules(Event $event, ?Product $product): array
    {
        return [
            'name' => ['required', 'string', 'max:120', Rule::unique('products')->where('event_id', $event->id)->ignore($product?->id)],
            'description' => ['nullable', 'string', 'max:500'],
            'sku' => ['nullable', 'string', 'max:64', 'regex:/^[A-Za-z0-9._-]+$/', Rule::unique('products')->where('event_id', $event->id)->ignore($product?->id)],
            'category' => ['nullable', 'uuid'],
            'vat_rate' => ['required', 'string', Rule::in(Product::VAT_RATES)],
            'deposit_amount' => ['nullable', 'integer', 'min:0', 'max:10000'],
            'sort_order' => ['nullable', 'integer', 'min:0', 'max:100000'],
            'is_active' => ['nullable', 'boolean'],
        ];
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function attributes(Event $event, array $data, bool $partial = false): array
    {
        $attributes = [];
        foreach (['name', 'description', 'sku', 'vat_rate'] as $field) {
            if (array_key_exists($field, $data)) {
                $attributes[$field] = $data[$field];
            }
        }
        foreach (['deposit_amount', 'sort_order'] as $field) {
            if (array_key_exists($field, $data) && ($data[$field] !== null || $partial)) {
                $attributes[$field] = (int) $data[$field];
            }
        }
        if (array_key_exists('is_active', $data) && $data['is_active'] !== null) {
            $attributes['is_active'] = (bool) $data['is_active'];
        }
        if (array_key_exists('category', $data)) {
            $attributes['product_category_id'] = $data['category'] !== null ? ProductCategoryController::find($event, (string) $data['category'])->id : null;
        }
        if (! $partial) {
            $attributes['event_id'] = $event->id;
        }

        return $attributes;
    }

    /**
     * @param  list<string>  $uuids
     * @return list<int>
     */
    private function pointOfSaleIds(Event $event, array $uuids): array
    {
        $ids = PointOfSale::query()->where('event_id', $event->id)->whereIn('uuid', $uuids)->pluck('id')->all();
        if (count($ids) !== count(array_unique($uuids))) {
            abort(404);
        }

        return $ids;
    }

    private function user(Request $request): User
    {
        /** @var User */
        return $request->user();
    }
}
