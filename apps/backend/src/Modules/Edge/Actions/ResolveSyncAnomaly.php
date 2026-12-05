<?php

declare(strict_types=1);

namespace EventOS\Modules\Edge\Actions;

use EventOS\Modules\Audit\AuditLogger;
use EventOS\Modules\Edge\Models\LocalServer;
use EventOS\Modules\Edge\Models\OfflineTransaction;
use EventOS\Modules\Edge\Models\SyncAnomaly;
use EventOS\Modules\Identity\Models\User;
use EventOS\Shared\Exceptions\DomainRuleViolation;
use Illuminate\Support\Facades\DB;

/**
 * The auditable process that closes an entry of the sync anomaly register. Always a person,
 * always a note, always an audit entry; nothing is booked here except through the normal sync
 * checks (reprocess).
 *
 *  quarantine:
 *   dismiss     the record is not charged (e.g. forged or never a real payment); the local
 *               server's figures for its allocation stay higher than the cloud's until the
 *               allocation is settled or expires on the cloud's own figures;
 *   reprocess   the stored record goes through ProcessSyncBatch again, e.g. after the cause
 *               was fixed (device enrolled, allocation repaired). Accepted, conflict or already
 *               present → resolved as `reprocessed`; rejected again → stays open.
 *  review:
 *   acknowledge the flags were looked at; the transaction itself is unchanged.
 */
final class ResolveSyncAnomaly
{
    public function __construct(
        private readonly ProcessSyncBatch $process,
        private readonly AuditLogger $audit,
    ) {}

    /** @return array{anomaly: SyncAnomaly, result: array<string, mixed>|null} */
    public function __invoke(SyncAnomaly $anomaly, string $action, string $note, User $user): array
    {
        if ($anomaly->status !== SyncAnomaly::OPEN) {
            throw new DomainRuleViolation('anomaly_already_resolved', 'Deze afwijking is al afgehandeld.', 409);
        }
        $allowed = $anomaly->kind === SyncAnomaly::QUARANTINE ? ['dismiss', 'reprocess'] : ['acknowledge'];
        if (! in_array($action, $allowed, true)) {
            throw new DomainRuleViolation('invalid_resolution', 'Deze actie past niet bij dit soort afwijking.', 422, ['allowed' => $allowed]);
        }

        $result = null;
        if ($action === 'reprocess') {
            $raw = $anomaly->record !== null ? json_decode($anomaly->record, true) : null;
            if (! is_array($raw)) {
                throw new DomainRuleViolation('record_unavailable', 'Het oorspronkelijke record is niet bewaard en kan niet opnieuw verwerkt worden.', 422);
            }
            /** @var LocalServer $server */
            $server = LocalServer::query()->findOrFail($anomaly->local_server_id);
            $result = $this->process->reprocess($server, $anomaly->batch_uuid ?? (string) $anomaly->uuid, $raw);
            if ($result['status'] === 'rejected') {
                $this->audit->record('edge.anomaly.reprocess_rejected', $anomaly, ['code' => $result['code'], 'note' => $note], null, $user);

                return ['anomaly' => $anomaly->refresh(), 'result' => $result];
            }
        }

        $resolved = DB::transaction(function () use ($anomaly, $action, $note, $user, $result): SyncAnomaly {
            /** @var SyncAnomaly $locked */
            $locked = SyncAnomaly::query()->whereKey($anomaly->id)->lockForUpdate()->firstOrFail();
            if ($locked->status !== SyncAnomaly::OPEN) {
                throw new DomainRuleViolation('anomaly_already_resolved', 'Deze afwijking is al afgehandeld.', 409);
            }
            $txId = $locked->offline_transaction_id;
            if ($result !== null && isset($result['tx'])) {
                $txId = OfflineTransaction::query()->where('uuid', $result['tx'])->value('id') ?? $txId;
            }
            $locked->forceFill([
                'status' => SyncAnomaly::RESOLVED,
                'resolution' => match ($action) {
                    'dismiss' => 'dismissed',
                    'reprocess' => 'reprocessed',
                    default => 'acknowledged',
                },
                'offline_transaction_id' => $txId,
                'resolved_at' => now(),
                'resolved_by_user_id' => $user->id,
                'resolution_note' => $note,
            ])->save();

            return $locked;
        });

        $this->audit->record('edge.anomaly.'.$resolved->resolution, $resolved, array_filter([
            'kind' => $resolved->kind,
            'code' => $resolved->code,
            'tx' => $resolved->tx,
            'amount' => $resolved->amount,
            'result' => $result['status'] ?? null,
            'note' => $note,
        ], fn ($v) => $v !== null), null, $user);

        return ['anomaly' => $resolved, 'result' => $result];
    }
}
