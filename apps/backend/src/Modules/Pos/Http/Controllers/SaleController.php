<?php

declare(strict_types=1);

namespace EventOS\Modules\Pos\Http\Controllers;

use EventOS\Modules\Events\Models\Event;
use EventOS\Modules\Identity\Authorization\Permissions;
use EventOS\Modules\Identity\Models\User;
use EventOS\Modules\Payments\Http\Resources\RefundResource;
use EventOS\Modules\Pos\Actions\RefundSale;
use EventOS\Modules\Pos\Enums\SaleStatus;
use EventOS\Modules\Pos\Http\Resources\SaleResource;
use EventOS\Modules\Pos\Models\Sale;
use EventOS\Modules\Pos\Models\Terminal;
use EventOS\Modules\Pos\PosAccess;
use EventOS\Modules\Tenancy\Models\Organization;
use EventOS\Shared\Exceptions\DomainRuleViolation;
use EventOS\Shared\Http\IdempotencyKey;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;

/**
 * Sales history, receipts, voids and refunds.
 *
 * Rights:
 *  - history of the whole event: event.sales.view;
 *  - a receipt: event.sales.view, or the cashier who made it / a user of that terminal;
 *  - void: event.sales.void, own sale, within pos.void_window_minutes, still assigned to the
 *    terminal; or event.refunds.create (any sale, any time);
 *  - refund (lines or everything left): event.refunds.create.
 */
final class SaleController
{
    public const RELATIONS = ['event', 'pointOfSale', 'terminal', 'wallet', 'user', 'journalEntry', 'items.product', 'refunds'];

    public function __construct(private readonly PosAccess $access) {}

    public function index(Request $request, Organization $organization, Event $event): AnonymousResourceCollection
    {
        Gate::authorize('viewSales', $event);
        $data = $request->validate([
            'point_of_sale' => ['nullable', 'uuid'],
            'terminal' => ['nullable', 'uuid'],
            'wallet' => ['nullable', 'uuid'],
            'cashier' => ['nullable', 'uuid'],
            'status' => ['nullable', Rule::enum(SaleStatus::class)],
            'from' => ['nullable', 'date'],
            'until' => ['nullable', 'date'],
            'limit' => ['nullable', 'integer', 'min:1', 'max:200'],
        ]);

        $sales = Sale::query()->with(self::RELATIONS)
            ->where('event_id', $event->id)
            ->when($data['point_of_sale'] ?? null, fn ($q, $v) => $q->whereHas('pointOfSale', fn ($w) => $w->where('uuid', $v)))
            ->when($data['terminal'] ?? null, fn ($q, $v) => $q->whereHas('terminal', fn ($w) => $w->where('uuid', $v)))
            ->when($data['wallet'] ?? null, fn ($q, $v) => $q->whereHas('wallet', fn ($w) => $w->where('uuid', $v)))
            ->when($data['cashier'] ?? null, fn ($q, $v) => $q->whereHas('user', fn ($w) => $w->where('uuid', $v)))
            ->when($data['status'] ?? null, fn ($q, $v) => $q->where('status', $v))
            ->when($data['from'] ?? null, fn ($q, $v) => $q->where('created_at', '>=', $v))
            ->when($data['until'] ?? null, fn ($q, $v) => $q->where('created_at', '<', $v))
            ->orderByDesc('id')
            ->cursorPaginate((int) ($data['limit'] ?? 50));

        return SaleResource::collection($sales);
    }

    public function show(Request $request, Organization $organization, Event $event, string $sale): SaleResource
    {
        $model = self::find($event, $sale);
        $user = $this->user($request);
        $allowed = Gate::allows('viewSales', $event)
            || ($model->user_id === $user->id && Gate::allows('createSales', $event))
            || $this->access->canUseTerminal($user, $this->terminalOf($model));
        abort_unless($allowed, 403);

        return SaleResource::make($model->load(self::RELATIONS));
    }

    /** Cancel a whole sale at the register shortly after it was made. */
    public function void(Request $request, Organization $organization, Event $event, string $sale, RefundSale $refund): JsonResponse
    {
        $model = self::find($event, $sale);
        $user = $this->user($request);
        $key = IdempotencyKey::from($request);
        $reason = $request->validate(['reason' => ['nullable', 'string', 'max:120']])['reason'] ?? null;

        if (! Gate::allows('createRefunds', $event)) {
            abort_unless(Gate::allows('voidSales', $event) && $this->access->canUseTerminal($user, $this->terminalOf($model), Permissions::EVENT_SALES_VOID), 403);
            abort_unless($model->user_id === $user->id, 403, 'Je kan enkel je eigen verkopen annuleren.');
            $window = (int) config('eventos.pos.void_window_minutes', 10);
            if ($model->created_at->lt(now()->subMinutes($window))) {
                throw new DomainRuleViolation('void_window_expired', "Een verkoop kan maar tot {$window} minuten na de betaling geannuleerd worden. Vraag een verantwoordelijke om een terugbetaling.");
            }
        }

        $result = $refund($model, null, $key, $user, $reason, void: true);

        return response()->json(['data' => [
            'refund' => RefundResource::make($result['refund']->load(['sale', 'paymentIntent'])),
            'sale' => SaleResource::make($model->refresh()->load(self::RELATIONS)),
        ]], $result['created'] ? 201 : 200);
    }

    /** Refund lines of a sale (or everything that is left) to the wallet. */
    public function refund(Request $request, Organization $organization, Event $event, string $sale, RefundSale $refund): JsonResponse
    {
        Gate::authorize('createRefunds', $event);
        $model = self::find($event, $sale);
        $key = IdempotencyKey::from($request);
        $data = $request->validate([
            'items' => ['nullable', 'array', 'min:1', 'max:50'],
            'items.*.line' => ['required', 'integer', 'min:1'],
            'items.*.quantity' => ['required', 'integer', 'min:1'],
            'reason' => ['nullable', 'string', 'max:160'],
        ]);

        $result = $refund($model, $data['items'] ?? null, $key, $this->user($request), $data['reason'] ?? null);

        return response()->json(['data' => [
            'refund' => RefundResource::make($result['refund']->load(['sale', 'paymentIntent'])),
            'sale' => SaleResource::make($model->refresh()->load(self::RELATIONS)),
        ]], $result['created'] ? 201 : 200);
    }

    public static function find(Event $event, string $uuid): Sale
    {
        return Sale::query()->where('event_id', $event->id)->where('uuid', $uuid)->firstOrFail();
    }

    private function terminalOf(Sale $sale): Terminal
    {
        /** @var Terminal */
        return Terminal::query()->findOrFail($sale->terminal_id);
    }

    private function user(Request $request): User
    {
        /** @var User */
        return $request->user();
    }
}
