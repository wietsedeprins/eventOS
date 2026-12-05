<?php

declare(strict_types=1);

namespace EventOS\Modules\Edge\Actions;

use EventOS\Modules\Catalog\Models\Product;
use EventOS\Modules\Catalog\Models\ProductPrice;
use EventOS\Modules\Edge\Models\LocalServer;
use EventOS\Modules\Edge\Models\OfflinePolicy;
use EventOS\Modules\Edge\Models\PosDevice;
use EventOS\Modules\Edge\Support\Protocol;
use EventOS\Modules\Edge\Support\SignedDocument;
use EventOS\Modules\Events\Models\Event;
use EventOS\Modules\Identity\Models\User;
use EventOS\Modules\Pos\Models\PointOfSale;
use EventOS\Modules\Pos\Models\Terminal;
use EventOS\Modules\Pos\PosAccess;
use EventOS\Modules\Tenancy\Models\Membership;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Signed configuration snapshot for a local server: event, offline policy, points of sale
 * with their terminals and sellable products at the effective price, and the enrolled POS
 * devices (fingerprint + public key, revocations included). The local server only authorizes
 * against a snapshot whose Ed25519 signature it verified.
 *
 * Per terminal the staff who may work it (PosAccess) and have set a kassa-PIN: user uuid, name
 * and the bcrypt hash of the PIN. The local server verifies staff sign-in against these, also
 * offline; the hashes never leave the local server (the POS only gets names).
 */
final class BuildEdgeConfig
{
    public function __construct(private readonly SignedDocument $documents, private readonly PosAccess $access) {}

    /** @return array{data: string, signature: string, key_id: string, algorithm: string, version: string} */
    public function __invoke(LocalServer $server): array
    {
        /** @var Event $event */
        $event = Event::query()->findOrFail($server->event_id);

        $products = Product::query()->with('category')->where('event_id', $event->id)->orderBy('sort_order')->orderBy('name')->get()->keyBy('id');
        $prices = ProductPrice::query()->whereIn('product_id', $products->keys())->whereNull('valid_until')->get();
        $links = DB::table('point_of_sale_products')->whereIn('product_id', $products->keys())->orderBy('sort_order')->get()->groupBy('point_of_sale_id');

        $staff = $this->staffCandidates($event);

        $pointsOfSale = [];
        foreach (PointOfSale::query()->where('event_id', $event->id)->orderBy('name')->get() as $pos) {
            $catalog = [];
            foreach ($links->get($pos->id, collect()) as $link) {
                /** @var Product|null $product */
                $product = $products->get($link->product_id);
                if ($product === null || ! $product->is_active || ($product->category !== null && ! $product->category->is_active)) {
                    continue;
                }
                $price = $prices->first(fn (ProductPrice $p) => $p->product_id === $product->id && $p->point_of_sale_id === $pos->id)
                    ?? $prices->first(fn (ProductPrice $p) => $p->product_id === $product->id && $p->point_of_sale_id === null);
                if ($price === null) {
                    continue;
                }
                $catalog[] = [
                    'product' => $product->uuid,
                    'name' => $product->name,
                    'category' => $product->category?->uuid,
                    'price' => $price->uuid,
                    'unit' => $price->amount,
                    'vat' => $product->vat_rate,
                    'deposit' => $product->deposit_amount,
                ];
            }
            $pointsOfSale[] = [
                'uuid' => $pos->uuid,
                'name' => $pos->name,
                'active' => $pos->is_active,
                'terminals' => Terminal::query()->where('point_of_sale_id', $pos->id)->orderBy('name')->get()
                    ->map(fn (Terminal $t) => [
                        'uuid' => $t->uuid,
                        'name' => $t->name,
                        'active' => $t->isActive(),
                        'staff' => $staff->filter(fn (User $u) => $this->access->memberMayUseTerminal($u, $t))
                            ->map(fn (User $u) => ['user' => $u->uuid, 'name' => $u->name, 'pin_hash' => $u->pos_pin_hash])->values()->all(),
                    ])->all(),
                'catalog' => $catalog,
            ];
        }

        $categories = $products->pluck('category')->filter()->unique('id')->filter(fn ($c) => $c->is_active)
            ->sortBy([['sort_order', 'asc'], ['name', 'asc']])
            ->map(fn ($c) => ['uuid' => $c->uuid, 'name' => $c->name])->values()->all();

        $terminals = Terminal::query()->where('event_id', $event->id)->pluck('uuid', 'id');
        $devices = PosDevice::query()->where('event_id', $event->id)->where('local_server_id', $server->id)->whereIn('status', [PosDevice::ACTIVE, PosDevice::REVOKED])
            ->orderBy('id')->get()
            ->map(fn (PosDevice $d) => [
                'uuid' => $d->uuid,
                'name' => $d->name,
                'terminal' => $terminals[$d->terminal_id] ?? null,
                'status' => $d->status,
                'fingerprint' => $d->certificate_fingerprint,
                'public_key' => $d->public_key_pem,
                'revoked_at' => $d->revoked_at !== null ? Protocol::time($d->revoked_at) : null,
            ])->all();

        $body = [
            'event' => [
                'uuid' => $event->uuid,
                'name' => $event->name,
                'status' => $event->status->value,
                'currency' => $event->currency,
                'starts_at' => Protocol::time($event->starts_at),
                'ends_at' => Protocol::time($event->ends_at),
            ],
            'server' => ['uuid' => $server->uuid, 'name' => $server->name],
            'policy' => OfflinePolicy::for($event)->limits(),
            'categories' => $categories,
            'points_of_sale' => $pointsOfSale,
            'devices' => $devices,
        ];
        // The version only changes when the content changes, so the server can poll cheaply.
        $version = substr(hash('sha256', json_encode($body, JSON_THROW_ON_ERROR)), 0, 16);

        return $this->documents->sign(['v' => Protocol::VERSION, 'type' => 'edge_config', 'version' => $version, 'issued_at' => Protocol::time(now())] + $body) + ['version' => $version];
    }

    /**
     * Active members of the organization with a kassa-PIN; PosAccess decides per terminal.
     *
     * @return Collection<int, User>
     */
    private function staffCandidates(Event $event): Collection
    {
        $members = Membership::query()->where('organization_id', $event->organization_id)->select('user_id');

        return User::query()->whereIn('id', $members)->whereNotNull('pos_pin_hash')->orderBy('name')->get()
            ->filter(fn (User $u) => $u->isActive())->values();
    }
}
