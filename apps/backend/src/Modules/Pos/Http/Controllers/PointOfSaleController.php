<?php

declare(strict_types=1);

namespace EventOS\Modules\Pos\Http\Controllers;

use EventOS\Modules\Audit\AuditLogger;
use EventOS\Modules\Catalog\Http\Resources\ProductResource;
use EventOS\Modules\Catalog\Models\Product;
use EventOS\Modules\Events\Models\Event;
use EventOS\Modules\Identity\Models\User;
use EventOS\Modules\Pos\Enums\PointOfSaleType;
use EventOS\Modules\Pos\Http\Resources\PointOfSaleResource;
use EventOS\Modules\Pos\Http\Resources\TerminalResource;
use EventOS\Modules\Pos\Models\PointOfSale;
use EventOS\Modules\Pos\Models\Terminal;
use EventOS\Modules\Tenancy\Models\Organization;
use EventOS\Shared\Saas\Entitlements;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;

/** Bars, food stands, cash registers… of an event, their terminals and the products they sell. */
final class PointOfSaleController
{
    public function __construct(
        private readonly AuditLogger $audit,
        private readonly Entitlements $entitlements,
    ) {}

    public function index(Request $request, Organization $organization, Event $event): AnonymousResourceCollection
    {
        Gate::authorize('managePos', $event);
        $type = $request->validate(['type' => ['nullable', Rule::enum(PointOfSaleType::class)]])['type'] ?? null;

        return PointOfSaleResource::collection(
            PointOfSale::query()->with('terminals')->withCount('products')
                ->where('event_id', $event->id)
                ->when($type, fn ($q, $t) => $q->where('type', $t))
                ->orderBy('name')->get()
        );
    }

    public function store(Request $request, Organization $organization, Event $event): JsonResponse
    {
        Gate::authorize('managePos', $event);
        $data = $request->validate([
            'name' => ['required', 'string', 'max:80', Rule::unique('points_of_sale')->where('event_id', $event->id)],
            'type' => ['required', Rule::enum(PointOfSaleType::class)],
            'location' => ['nullable', 'string', 'max:120'],
            'is_active' => ['nullable', 'boolean'],
            'terminals' => ['nullable', 'integer', 'min:0', 'max:50'], // create N terminals right away
        ]);

        $pos = DB::transaction(function () use ($event, $data, $request): PointOfSale {
            $terminals = (int) ($data['terminals'] ?? 0);
            if ($terminals > 0) {
                $this->entitlements->lockOrganization($event->organization_id);
                $this->entitlements->ensureWithinLimit($event->organization_id, Entitlements::LIMIT_TERMINALS, $terminals);
            }

            $pos = PointOfSale::query()->create([
                'event_id' => $event->id,
                'name' => $data['name'],
                'type' => $data['type'],
                'location' => $data['location'] ?? null,
                'is_active' => $data['is_active'] ?? true,
            ]);
            for ($i = 1; $i <= $terminals; $i++) {
                Terminal::query()->create(['event_id' => $event->id, 'point_of_sale_id' => $pos->id, 'name' => 'Terminal '.$i]);
            }
            $this->audit->record('point_of_sale.created', $pos, ['name' => $pos->name, 'type' => $pos->type->value], null, $this->user($request));

            return $pos;
        });

        return response()->json(['data' => PointOfSaleResource::make($pos->load('terminals')->loadCount('products'))], 201);
    }

    public function show(Organization $organization, Event $event, string $pointOfSale): PointOfSaleResource
    {
        Gate::authorize('managePos', $event);

        return PointOfSaleResource::make(self::find($event, $pointOfSale)->load('terminals')->loadCount('products'));
    }

    public function update(Request $request, Organization $organization, Event $event, string $pointOfSale): PointOfSaleResource
    {
        Gate::authorize('managePos', $event);
        $pos = self::find($event, $pointOfSale);
        $data = $request->validate([
            'name' => ['sometimes', 'string', 'max:80', Rule::unique('points_of_sale')->where('event_id', $event->id)->ignore($pos->id)],
            'type' => ['sometimes', Rule::enum(PointOfSaleType::class)],
            'location' => ['sometimes', 'nullable', 'string', 'max:120'],
            'is_active' => ['sometimes', 'boolean'],
        ]);

        $pos->update($data);
        $this->audit->record('point_of_sale.updated', $pos, $data, null, $this->user($request));

        return PointOfSaleResource::make($pos->load('terminals')->loadCount('products'));
    }

    /** Products sold at this point of sale, with the price that applies there. */
    public function products(Organization $organization, Event $event, string $pointOfSale): AnonymousResourceCollection
    {
        Gate::authorize('managePos', $event);
        $pos = self::find($event, $pointOfSale);

        return ProductResource::collection($pos->products()->with(['category', 'currentPrices.pointOfSale', 'pointsOfSale'])->orderBy('point_of_sale_products.sort_order')->orderBy('products.name')->get());
    }

    /** Replace the product list of the point of sale (order of the list = order on the terminal). */
    public function syncProducts(Request $request, Organization $organization, Event $event, string $pointOfSale): AnonymousResourceCollection
    {
        Gate::authorize('managePos', $event);
        $pos = self::find($event, $pointOfSale);
        $uuids = $request->validate(['products' => ['present', 'array', 'max:500'], 'products.*' => ['uuid', 'distinct']])['products'];

        $ids = Product::query()->where('event_id', $event->id)->whereIn('uuid', $uuids)->pluck('id', 'uuid');
        if ($ids->count() !== count($uuids)) {
            abort(404);
        }
        $sync = [];
        foreach (array_values($uuids) as $i => $uuid) {
            $sync[$ids[$uuid]] = ['organization_id' => $event->organization_id, 'sort_order' => $i];
        }
        $pos->products()->sync($sync);
        $this->audit->record('point_of_sale.products_synced', $pos, ['count' => count($sync)], null, $this->user($request));

        return $this->products($organization, $event, $pointOfSale);
    }

    public function attachProduct(Request $request, Organization $organization, Event $event, string $pointOfSale, string $product): Response
    {
        Gate::authorize('managePos', $event);
        $pos = self::find($event, $pointOfSale);
        $model = Product::query()->where('event_id', $event->id)->where('uuid', $product)->firstOrFail();
        $pos->products()->syncWithoutDetaching([$model->id => ['organization_id' => $event->organization_id]]);

        return response()->noContent();
    }

    public function detachProduct(Request $request, Organization $organization, Event $event, string $pointOfSale, string $product): Response
    {
        Gate::authorize('managePos', $event);
        $pos = self::find($event, $pointOfSale);
        $model = Product::query()->where('event_id', $event->id)->where('uuid', $product)->firstOrFail();
        $pos->products()->detach($model->id);

        return response()->noContent();
    }

    public function terminals(Organization $organization, Event $event, string $pointOfSale): AnonymousResourceCollection
    {
        Gate::authorize('managePos', $event);

        return TerminalResource::collection(self::find($event, $pointOfSale)->terminals()->orderBy('name')->get());
    }

    public function storeTerminal(Request $request, Organization $organization, Event $event, string $pointOfSale): JsonResponse
    {
        Gate::authorize('managePos', $event);
        $pos = self::find($event, $pointOfSale);
        $data = $request->validate([
            'name' => ['required', 'string', 'max:80', Rule::unique('terminals')->where('point_of_sale_id', $pos->id)],
        ]);

        $terminal = DB::transaction(function () use ($event, $pos, $data, $request): Terminal {
            $this->entitlements->lockOrganization($event->organization_id);
            $this->entitlements->ensureWithinLimit($event->organization_id, Entitlements::LIMIT_TERMINALS);
            $terminal = Terminal::query()->create(['event_id' => $event->id, 'point_of_sale_id' => $pos->id, 'name' => $data['name']]);
            $this->audit->record('terminal.created', $terminal, ['name' => $terminal->name, 'point_of_sale' => $pos->uuid], null, $this->user($request));

            return $terminal;
        });

        return response()->json(['data' => TerminalResource::make($terminal->load('pointOfSale'))], 201);
    }

    public function updateTerminal(Request $request, Organization $organization, Event $event, string $terminal): TerminalResource
    {
        Gate::authorize('managePos', $event);
        $model = Terminal::query()->where('event_id', $event->id)->where('uuid', $terminal)->firstOrFail();
        $data = $request->validate([
            'name' => ['sometimes', 'string', 'max:80', Rule::unique('terminals')->where('point_of_sale_id', $model->point_of_sale_id)->ignore($model->id)],
            'status' => ['sometimes', Rule::in([Terminal::ACTIVE, Terminal::DISABLED])],
        ]);

        DB::transaction(function () use ($model, $data, $event, $request): void {
            // Disabling is always possible (a lost or stolen terminal); reactivating takes a free seat.
            if (($data['status'] ?? null) === Terminal::ACTIVE && $model->status !== Terminal::ACTIVE) {
                $this->entitlements->ensureModule($event->organization_id, Entitlements::MODULE_POS);
                $this->entitlements->lockOrganization($event->organization_id);
                $this->entitlements->ensureWithinLimit($event->organization_id, Entitlements::LIMIT_TERMINALS);
            }
            $model->update($data);
            $this->audit->record('terminal.updated', $model, $data, null, $this->user($request));
        });

        return TerminalResource::make($model->load('pointOfSale'));
    }

    public static function find(Event $event, string $uuid): PointOfSale
    {
        return PointOfSale::query()->where('event_id', $event->id)->where('uuid', $uuid)->firstOrFail();
    }

    private function user(Request $request): User
    {
        /** @var User */
        return $request->user();
    }
}
