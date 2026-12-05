<?php

declare(strict_types=1);

namespace EventOS\Modules\Edge\Http\Controllers\Organizer;

use EventOS\Modules\Audit\AuditLogger;
use EventOS\Modules\Edge\Actions\BuildSyncStatus;
use EventOS\Modules\Edge\Actions\ManageAllocations;
use EventOS\Modules\Edge\Actions\ManageEnrollment;
use EventOS\Modules\Edge\Actions\ResolveConflict;
use EventOS\Modules\Edge\Actions\ResolveSyncAnomaly;
use EventOS\Modules\Edge\Models\LocalServer;
use EventOS\Modules\Edge\Models\OfflinePolicy;
use EventOS\Modules\Edge\Models\OfflineTransaction;
use EventOS\Modules\Edge\Models\PosDevice;
use EventOS\Modules\Edge\Models\SyncAnomaly;
use EventOS\Modules\Events\Models\Event;
use EventOS\Modules\Identity\Models\User;
use EventOS\Modules\Pos\Models\Terminal;
use EventOS\Modules\Tenancy\Models\Organization;
use EventOS\Modules\Wallet\Models\WalletReservation;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;

/**
 * Organizer side of the event network: local servers, POS devices, offline policy, sync status
 * and offline payments waiting for a decision. Requires event.pos.manage.
 */
final class EdgeManagementController
{
    public function __construct(private readonly ManageEnrollment $enrollment, private readonly AuditLogger $audit) {}

    public function servers(Organization $organization, Event $event): JsonResponse
    {
        Gate::authorize('managePos', $event);

        return response()->json(['data' => LocalServer::query()->where('event_id', $event->id)->orderBy('name')->get()->map(fn (LocalServer $s) => self::server($s))->all()]);
    }

    public function storeServer(Request $request, Organization $organization, Event $event): JsonResponse
    {
        Gate::authorize('managePos', $event);
        $data = $request->validate(['name' => ['required', 'string', 'max:80', Rule::unique('local_servers')->where('event_id', $event->id)]]);
        $result = $this->enrollment->registerServer($event, $data['name'], self::user($request));

        return response()->json(['data' => self::server($result['server']) + ['enrollment_code' => $result['code']]], 201);
    }

    public function revokeServer(Request $request, Organization $organization, Event $event, string $server): JsonResponse
    {
        Gate::authorize('managePos', $event);
        $model = LocalServer::query()->where('event_id', $event->id)->where('uuid', $server)->firstOrFail();

        return response()->json(['data' => self::server($this->enrollment->revokeServer($model, self::user($request)))]);
    }

    public function devices(Organization $organization, Event $event): JsonResponse
    {
        Gate::authorize('managePos', $event);
        $terminals = Terminal::query()->where('event_id', $event->id)->pluck('uuid', 'id');
        $servers = LocalServer::query()->where('event_id', $event->id)->pluck('uuid', 'id');

        return response()->json(['data' => PosDevice::query()->where('event_id', $event->id)->orderBy('name')->get()
            ->map(fn (PosDevice $d) => self::device($d, $terminals, $servers))->all()]);
    }

    public function storeDevice(Request $request, Organization $organization, Event $event): JsonResponse
    {
        Gate::authorize('managePos', $event);
        $data = $request->validate(['terminal' => ['required', 'uuid'], 'name' => ['required', 'string', 'max:80']]);
        $terminal = Terminal::query()->where('event_id', $event->id)->where('uuid', $data['terminal'])->firstOrFail();
        $result = $this->enrollment->registerDevice($event, $terminal, $data['name'], self::user($request));

        return response()->json(['data' => self::device($result['device'], collect([$terminal->id => $terminal->uuid]), collect()) + [
            'enrollment_code' => $result['code'],
            'ca_certificate' => $result['ca_certificate'],
        ]], 201);
    }

    public function revokeDevice(Request $request, Organization $organization, Event $event, string $device): JsonResponse
    {
        Gate::authorize('managePos', $event);
        $model = PosDevice::query()->where('event_id', $event->id)->where('uuid', $device)->firstOrFail();
        $this->enrollment->revokeDevice($model, self::user($request));

        return response()->json(['data' => self::device($model, Terminal::query()->where('event_id', $event->id)->pluck('uuid', 'id'), LocalServer::query()->where('event_id', $event->id)->pluck('uuid', 'id'))]);
    }

    public function policy(Organization $organization, Event $event): JsonResponse
    {
        Gate::authorize('managePos', $event);

        return response()->json(['data' => OfflinePolicy::for($event)->limits()]);
    }

    public function updatePolicy(Request $request, Organization $organization, Event $event): JsonResponse
    {
        Gate::authorize('managePos', $event);
        $data = $request->validate([
            'max_transaction_amount' => ['sometimes', 'integer', 'min:100', 'max:100000'],
            'wallet_allocation_amount' => ['sometimes', 'integer', 'min:0', 'max:100000'],
            'max_wallet_unsynced_amount' => ['sometimes', 'integer', 'min:0', 'max:100000'],
            'max_terminal_unsynced_amount' => ['sometimes', 'integer', 'min:0', 'max:10000000'],
            'allocation_ttl_minutes' => ['sometimes', 'integer', 'min:5', 'max:4320'],
            'max_offline_minutes' => ['sometimes', 'integer', 'min:1', 'max:1440'],
            'clock_skew_seconds' => ['sometimes', 'integer', 'min:5', 'max:900'],
        ]);
        $policy = OfflinePolicy::query()->firstOrNew(['event_id' => $event->id], OfflinePolicy::defaults());
        $policy->fill($data)->save();
        $this->audit->record('offline_policy.updated', $event, $data, null, self::user($request));

        return response()->json(['data' => $policy->limits()]);
    }

    /** Sync status of the event network (dashboard). */
    public function status(Organization $organization, Event $event): JsonResponse
    {
        Gate::authorize('managePos', $event);
        $servers = LocalServer::query()->where('event_id', $event->id)->get();
        $allocations = WalletReservation::query()->whereIn('local_server_id', $servers->pluck('id'))
            ->groupBy('status')->selectRaw('status, COUNT(*) AS n, SUM(amount) AS amount, SUM(consumed_amount) AS consumed')->get()->keyBy('status');
        $tx = OfflineTransaction::query()->where('event_id', $event->id)
            ->groupBy('status')->selectRaw('status, COUNT(*) AS n, SUM(amount) AS amount')->get()->keyBy('status');
        $flagged = OfflineTransaction::query()->where('event_id', $event->id)->whereNotNull('flags')->count();

        return response()->json(['data' => [
            'servers' => $servers->map(fn (LocalServer $s) => self::server($s))->all(),
            'allocations' => $allocations->map(fn ($r) => ['count' => (int) $r->n, 'amount' => (int) $r->amount, 'consumed' => (int) $r->consumed])->all(),
            'transactions' => $tx->map(fn ($r) => ['count' => (int) $r->n, 'amount' => (int) $r->amount])->all(),
            'flagged_transactions' => $flagged,
        ]]);
    }

    public function transactions(Request $request, Organization $organization, Event $event): JsonResponse
    {
        Gate::authorize('managePos', $event);
        $status = $request->validate(['status' => ['nullable', Rule::in([OfflineTransaction::ACCEPTED, OfflineTransaction::CONFLICT, OfflineTransaction::WRITTEN_OFF])], 'flagged' => ['nullable', 'boolean']]);
        $rows = OfflineTransaction::query()->with(['wallet:id,uuid', 'device:id,uuid,name', 'localServer:id,uuid,name', 'reservation:id,uuid', 'sale:id,uuid'])
            ->where('event_id', $event->id)
            ->when($status['status'] ?? null, fn ($q, $s) => $q->where('status', $s))
            ->when($request->boolean('flagged'), fn ($q) => $q->whereNotNull('flags'))
            ->orderByDesc('id')->paginate(50);

        return response()->json([
            'data' => collect($rows->items())->map(fn (OfflineTransaction $t) => self::transaction($t))->all(),
            'meta' => ['current_page' => $rows->currentPage(), 'last_page' => $rows->lastPage(), 'total' => $rows->total()],
        ]);
    }

    public function resolve(Request $request, Organization $organization, Event $event, string $transaction, ResolveConflict $resolve): JsonResponse
    {
        Gate::authorize('managePos', $event);
        Gate::authorize('viewFinance', $event);
        $data = $request->validate(['action' => ['required', Rule::in(['accept', 'write_off'])], 'note' => ['required', 'string', 'max:500']]);
        $model = OfflineTransaction::query()->where('event_id', $event->id)->where('uuid', $transaction)->firstOrFail();
        $resolved = $resolve($model, $data['action'], $data['note'], self::user($request));

        return response()->json(['data' => self::transaction($resolved->load(['wallet:id,uuid', 'device:id,uuid,name', 'localServer:id,uuid,name', 'reservation:id,uuid', 'sale:id,uuid']))]);
    }

    /** Synchronization status per local server (Sprint 8). */
    public function syncStatus(Organization $organization, Event $event, BuildSyncStatus $status): JsonResponse
    {
        Gate::authorize('managePos', $event);

        return response()->json(['data' => $status->forEvent($event)]);
    }

    /** The sync anomaly register: quarantined records and transactions with review flags. */
    public function anomalies(Request $request, Organization $organization, Event $event): JsonResponse
    {
        Gate::authorize('managePos', $event);
        $filters = $request->validate([
            'status' => ['nullable', Rule::in([SyncAnomaly::OPEN, SyncAnomaly::RESOLVED])],
            'kind' => ['nullable', Rule::in([SyncAnomaly::QUARANTINE, SyncAnomaly::REVIEW])],
            'server' => ['nullable', 'uuid'],
        ]);
        $rows = SyncAnomaly::query()->with(['localServer:id,uuid,name', 'transaction:id,uuid,status'])
            ->where('event_id', $event->id)
            ->when($filters['status'] ?? null, fn ($q, $v) => $q->where('status', $v))
            ->when($filters['kind'] ?? null, fn ($q, $v) => $q->where('kind', $v))
            ->when($filters['server'] ?? null, fn ($q, $v) => $q->whereIn('local_server_id', LocalServer::query()->where('uuid', $v)->select('id')))
            ->orderByDesc('id')->paginate(50);

        return response()->json([
            'data' => collect($rows->items())->map(fn (SyncAnomaly $a) => self::anomaly($a, false))->all(),
            'meta' => ['current_page' => $rows->currentPage(), 'last_page' => $rows->lastPage(), 'total' => $rows->total()],
        ]);
    }

    public function anomalyDetail(Organization $organization, Event $event, string $anomaly): JsonResponse
    {
        Gate::authorize('managePos', $event);
        $model = SyncAnomaly::query()->with(['localServer:id,uuid,name', 'transaction:id,uuid,status'])->where('event_id', $event->id)->where('uuid', $anomaly)->firstOrFail();

        return response()->json(['data' => self::anomaly($model, true)]);
    }

    public function resolveAnomaly(Request $request, Organization $organization, Event $event, string $anomaly, ResolveSyncAnomaly $resolve): JsonResponse
    {
        Gate::authorize('managePos', $event);
        Gate::authorize('viewFinance', $event);
        $data = $request->validate([
            'action' => ['required', Rule::in(['dismiss', 'reprocess', 'acknowledge'])],
            'note' => ['required', 'string', 'min:5', 'max:500'],
        ]);
        $model = SyncAnomaly::query()->where('event_id', $event->id)->where('uuid', $anomaly)->firstOrFail();
        $outcome = $resolve($model, $data['action'], $data['note'], self::user($request));

        return response()->json(['data' => self::anomaly($outcome['anomaly']->load(['localServer:id,uuid,name', 'transaction:id,uuid,status']), false) + ['reprocess_result' => $outcome['result']]]);
    }

    public function recall(Request $request, Organization $organization, Event $event, string $allocation, ManageAllocations $allocations): JsonResponse
    {
        Gate::authorize('managePos', $event);
        $reservation = WalletReservation::query()->where('uuid', $allocation)
            ->whereIn('local_server_id', LocalServer::query()->where('event_id', $event->id)->select('id'))->firstOrFail();
        $recalled = $allocations->recall($reservation, self::user($request));

        return response()->json(['data' => ['allocation' => $recalled->uuid, 'status' => $recalled->status, 'recall_requested_at' => $recalled->recall_requested_at?->toIso8601String()]]);
    }

    /** @return array<string, mixed> */
    private static function server(LocalServer $s): array
    {
        $unsettled = DB::table('wallet_reservations')->where('local_server_id', $s->id)->where('status', WalletReservation::ACTIVE);

        return [
            'id' => $s->uuid,
            'name' => $s->name,
            'status' => $s->status,
            'hostnames' => $s->hostnames ?? [],
            'certificate_fingerprint' => $s->certificate_fingerprint,
            'software_version' => $s->software_version,
            'enrollment_expires_at' => $s->enrollment_expires_at?->toIso8601String(),
            'enrolled_at' => $s->enrolled_at?->toIso8601String(),
            'last_seen_at' => $s->last_seen_at?->toIso8601String(),
            'last_sync_at' => $s->last_sync_at?->toIso8601String(),
            'last_server_seq' => $s->last_server_seq,
            'last_status' => $s->last_status,
            'active_allocations' => (clone $unsettled)->count(),
            'allocated_remaining' => (int) (clone $unsettled)->sum(DB::raw('amount - consumed_amount')),
            'revoked_at' => $s->revoked_at?->toIso8601String(),
        ];
    }

    /**
     * @param  Collection<int, string>  $terminals
     * @param  Collection<int, string>  $servers
     * @return array<string, mixed>
     */
    private static function device(PosDevice $d, $terminals, $servers): array
    {
        return [
            'id' => $d->uuid,
            'name' => $d->name,
            'status' => $d->status,
            'terminal' => $terminals[$d->terminal_id] ?? null,
            'local_server' => $d->local_server_id !== null ? ($servers[$d->local_server_id] ?? null) : null,
            'certificate_fingerprint' => $d->certificate_fingerprint,
            'last_device_seq' => $d->last_device_seq,
            'enrollment_expires_at' => $d->enrollment_expires_at?->toIso8601String(),
            'enrolled_at' => $d->enrolled_at?->toIso8601String(),
            'last_seen_at' => $d->last_seen_at?->toIso8601String(),
            'revoked_at' => $d->revoked_at?->toIso8601String(),
        ];
    }

    /** @return array<string, mixed> */
    private static function transaction(OfflineTransaction $t): array
    {
        return [
            'id' => $t->uuid,
            'status' => $t->status,
            'conflict_code' => $t->conflict_code,
            'flags' => $t->flags ?? [],
            'amount' => $t->amount,
            'wallet' => $t->wallet->uuid,
            'allocation' => $t->reservation->uuid,
            'device' => ['id' => $t->device->uuid, 'name' => $t->device->name],
            'local_server' => ['id' => $t->localServer->uuid, 'name' => $t->localServer->name],
            'sale' => $t->sale?->uuid,
            'device_seq' => $t->device_seq,
            'server_seq' => $t->server_seq,
            'authorized_at' => $t->authorized_at->toIso8601String(),
            'synced_at' => $t->created_at?->toIso8601String(),
            'resolved_at' => $t->resolved_at?->toIso8601String(),
            'resolution_note' => $t->resolution_note,
        ];
    }

    /** @return array<string, mixed> */
    private static function anomaly(SyncAnomaly $a, bool $withRecord): array
    {
        return array_filter([
            'id' => $a->uuid,
            'kind' => $a->kind,
            'code' => $a->code,
            'flags' => $a->flags ?? [],
            'status' => $a->status,
            'local_server' => ['id' => $a->localServer->uuid, 'name' => $a->localServer->name],
            'tx' => $a->tx,
            'transaction' => $a->transaction !== null ? ['id' => $a->transaction->uuid, 'status' => $a->transaction->status] : null,
            'server_seq' => $a->server_seq,
            'device_seq' => $a->device_seq,
            'amount' => $a->amount,
            'allocation' => $a->allocation_uuid,
            'wallet' => $a->wallet_uuid,
            'device' => $a->device_uuid,
            'batch' => $a->batch_uuid,
            'occurrences' => $a->occurrences,
            'first_seen_at' => $a->first_seen_at->toIso8601String(),
            'last_seen_at' => $a->last_seen_at->toIso8601String(),
            'resolution' => $a->resolution,
            'resolved_at' => $a->resolved_at?->toIso8601String(),
            'resolution_note' => $a->resolution_note,
            'record' => $withRecord && $a->record !== null ? json_decode($a->record, true) : null,
        ], fn ($v) => $v !== null);
    }

    private static function user(Request $request): User
    {
        /** @var User $user */
        $user = $request->user();

        return $user;
    }
}
