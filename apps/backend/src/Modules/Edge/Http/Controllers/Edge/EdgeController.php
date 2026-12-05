<?php

declare(strict_types=1);

namespace EventOS\Modules\Edge\Http\Controllers\Edge;

use EventOS\Modules\Edge\Actions\BuildEdgeConfig;
use EventOS\Modules\Edge\Actions\ManageAllocations;
use EventOS\Modules\Edge\Actions\ManageEnrollment;
use EventOS\Modules\Edge\Actions\ProcessSyncBatch;
use EventOS\Modules\Edge\Http\Middleware\AuthenticateLocalServer;
use EventOS\Modules\Edge\Models\LocalServer;
use EventOS\Modules\Edge\Models\OfflineTransaction;
use EventOS\Modules\Edge\Support\Protocol;
use EventOS\Modules\Wallet\Models\Wallet;
use EventOS\Modules\Wallet\Models\WalletReservation;
use EventOS\Shared\Exceptions\DomainRuleViolation;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Edge API for an enrolled local server (bearer token; tenant = the server's organization).
 * Everything is additionally limited to the server's own event and its own allocations.
 */
final class EdgeController
{
    public function config(Request $request, BuildEdgeConfig $config): JsonResponse
    {
        $signed = $config(AuthenticateLocalServer::server($request));
        if ($request->query('version') === $signed['version']) {
            return response()->json(['data' => ['version' => $signed['version'], 'unchanged' => true]]);
        }

        return response()->json(['data' => $signed]);
    }

    public function enrollDevice(Request $request, ManageEnrollment $enrollment): JsonResponse
    {
        $data = $request->validate(['code' => ['required', 'string', 'max:32'], 'csr' => ['required', 'string', 'max:8192']]);

        return response()->json(['data' => $enrollment->enrollDevice(AuthenticateLocalServer::server($request), $data['code'], $data['csr'])], 201);
    }

    public function allocate(Request $request, ManageAllocations $allocations): JsonResponse
    {
        $data = $request->validate(['idempotency_key' => ['required', 'string', 'min:8', 'max:48', 'regex:/^[A-Za-z0-9_-]+$/']]);

        return response()->json(['data' => $allocations->allocate(AuthenticateLocalServer::server($request), $data['idempotency_key'])]);
    }

    public function allocations(Request $request, ManageAllocations $allocations): JsonResponse
    {
        return response()->json(['data' => $allocations->states(AuthenticateLocalServer::server($request))]);
    }

    public function release(Request $request, string $allocation, ManageAllocations $allocations): JsonResponse
    {
        $server = AuthenticateLocalServer::server($request);
        $data = $request->validate([
            'consumed_amount' => ['required', 'integer', 'min:0'],
            'transaction_count' => ['required', 'integer', 'min:0'],
        ]);
        /** @var WalletReservation|null $reservation */
        $reservation = WalletReservation::query()->where('uuid', $allocation)->where('local_server_id', $server->id)->first();
        if ($reservation === null) {
            throw new DomainRuleViolation('allocation_not_found', 'Onbekende allocatie.', 404);
        }
        $released = $allocations->release($server, $reservation, (int) $data['consumed_amount'], (int) $data['transaction_count']);

        return response()->json(['data' => [
            'allocation' => $released->uuid,
            'status' => $released->status,
            'amount' => $released->amount,
            'consumed_amount' => $released->consumed_amount,
            'released_amount' => $released->status === WalletReservation::ACTIVE ? 0 : $released->remaining(),
        ]]);
    }

    public function sync(Request $request, ProcessSyncBatch $process): JsonResponse
    {
        $data = $request->validate([
            'batch_uuid' => ['required', 'uuid'],
            'records' => ['required', 'array', 'min:1', 'max:'.(int) config('eventos.edge.max_records_per_batch')],
            'records.*' => ['array'],
        ]);
        $results = $process(AuthenticateLocalServer::server($request), strtolower($data['batch_uuid']), array_values($data['records']));

        return response()->json(['data' => ['batch_uuid' => $data['batch_uuid'], 'results' => $results]]);
    }

    public function heartbeat(Request $request): JsonResponse
    {
        $server = AuthenticateLocalServer::server($request);
        $data = $request->validate([
            'unsynced' => ['required', 'integer', 'min:0'],
            'last_server_seq' => ['required', 'integer', 'min:0'],
            'mode' => ['required', 'string', 'max:24'],
            'config_version' => ['nullable', 'string', 'max:32'],
            'software_version' => ['nullable', 'string', 'max:32'],
        ]);
        LocalServer::query()->whereKey($server->id)->update([
            'last_status' => json_encode($data + ['reported_at' => Protocol::time(now())]),
            'software_version' => $data['software_version'] ?? $server->software_version,
        ]);

        return response()->json(['data' => [
            'server_time' => Protocol::time(now()),
            'cloud_server_seq' => $server->last_server_seq,
            'status' => $server->status,
        ]]);
    }

    /** Per allocation: what the cloud booked, so the local server can compare with its own ledger. */
    public function reconciliation(Request $request): JsonResponse
    {
        $server = AuthenticateLocalServer::server($request);
        $reservations = WalletReservation::query()->where('local_server_id', $server->id)->orderBy('id')->get();
        $wallets = Wallet::query()->whereIn('id', $reservations->pluck('wallet_id'))->pluck('uuid', 'id');
        $tx = OfflineTransaction::query()->where('local_server_id', $server->id)
            ->groupBy('wallet_reservation_id', 'status')->selectRaw('wallet_reservation_id, status, COUNT(*) AS n, SUM(amount) AS total')->get()
            ->groupBy('wallet_reservation_id');

        return response()->json(['data' => [
            'server' => $server->uuid,
            'last_server_seq' => $server->last_server_seq,
            'last_record_hash' => $server->last_record_hash,
            'allocations' => $reservations->map(function (WalletReservation $r) use ($wallets, $tx): array {
                $byStatus = collect($tx->get($r->id, []))->keyBy('status');

                return [
                    'allocation' => $r->uuid,
                    'wallet' => $wallets[$r->wallet_id],
                    'status' => $r->status,
                    'amount' => $r->amount,
                    'consumed_amount' => $r->consumed_amount,
                    'transaction_count' => $r->transaction_count,
                    'conflicts' => (int) ($byStatus->get(OfflineTransaction::CONFLICT)->n ?? 0),
                    'written_off_amount' => (int) ($byStatus->get(OfflineTransaction::WRITTEN_OFF)->total ?? 0),
                    'known_amount' => (int) collect($tx->get($r->id, []))->sum('total'),
                    'known_count' => (int) collect($tx->get($r->id, []))->sum('n'),
                ];
            })->all(),
        ]]);
    }
}
