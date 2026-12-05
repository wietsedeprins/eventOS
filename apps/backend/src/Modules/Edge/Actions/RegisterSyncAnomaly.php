<?php

declare(strict_types=1);

namespace EventOS\Modules\Edge\Actions;

use EventOS\Modules\Edge\Models\LocalServer;
use EventOS\Modules\Edge\Models\OfflineTransaction;
use EventOS\Modules\Edge\Models\SyncAnomaly;
use EventOS\Modules\Edge\Support\Protocol;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;

/**
 * Writes the sync anomaly register (Sprint 8). Never books anything and never closes an entry:
 * closing is ResolveSyncAnomaly, by a person, with a note.
 */
final class RegisterSyncAnomaly
{
    /** Records larger than this are registered without their body (the claims are still kept). */
    private const MAX_RECORD_BYTES = 65536;

    /**
     * A record the cloud could not accept goes into quarantine, verbatim. The same record sent
     * again (same server, code and bytes) raises occurrences instead of adding an entry.
     *
     * @param  array<string, mixed>  $raw
     */
    public function quarantine(LocalServer $server, string $batchUuid, array $raw, string $code): SyncAnomaly
    {
        $body = json_encode($raw, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION) ?: '{}';
        $claims = self::claims($raw);
        $fingerprint = hash('sha256', 'quarantine|'.$code.'|'.hash('sha256', $body));
        $tooLarge = strlen($body) > self::MAX_RECORD_BYTES;

        return $this->upsert($server, $fingerprint, [
            'kind' => SyncAnomaly::QUARANTINE,
            'code' => $code,
            'batch_uuid' => $batchUuid,
            'record' => $tooLarge ? null : $body,
            'flags' => $tooLarge ? ['record_too_large'] : null,
        ] + $claims);
    }

    /**
     * A stored offline transaction with review flags. One entry per transaction.
     *
     * @param  list<string>  $flags
     */
    public function review(LocalServer $server, OfflineTransaction $tx, array $flags): SyncAnomaly
    {
        $device = json_decode($tx->device_payload, true);
        $auth = json_decode($tx->server_payload, true);

        return $this->upsert($server, hash('sha256', 'review|'.$tx->uuid), [
            'kind' => SyncAnomaly::REVIEW,
            'code' => $flags[0],
            'flags' => $flags,
            'tx' => $tx->uuid,
            'offline_transaction_id' => $tx->id,
            'batch_uuid' => $tx->batch_uuid,
            'server_seq' => $tx->server_seq,
            'device_seq' => $tx->device_seq,
            'amount' => $tx->amount,
            'allocation_uuid' => is_array($auth) ? ($auth['allocation'] ?? null) : null,
            'wallet_uuid' => is_array($auth) ? ($auth['wallet'] ?? null) : null,
            'device_uuid' => is_array($device) ? ($device['device'] ?? null) : null,
        ]);
    }

    /** @param  array<string, mixed>  $attributes */
    private function upsert(LocalServer $server, string $fingerprint, array $attributes): SyncAnomaly
    {
        $now = now();
        for ($attempt = 0; ; $attempt++) {
            try {
                return DB::transaction(function () use ($server, $fingerprint, $attributes, $now): SyncAnomaly {
                    /** @var SyncAnomaly|null $existing */
                    $existing = SyncAnomaly::query()->where('local_server_id', $server->id)->where('fingerprint', $fingerprint)->lockForUpdate()->first();
                    if ($existing !== null) {
                        $existing->forceFill([
                            'occurrences' => $existing->occurrences + 1,
                            'last_seen_at' => $now,
                            'batch_uuid' => $attributes['batch_uuid'] ?? $existing->batch_uuid,
                        ])->save();

                        return $existing;
                    }

                    return SyncAnomaly::query()->create($attributes + [
                        'event_id' => $server->event_id,
                        'local_server_id' => $server->id,
                        'fingerprint' => $fingerprint,
                        'occurrences' => 1,
                        'first_seen_at' => $now,
                        'last_seen_at' => $now,
                        'status' => SyncAnomaly::OPEN,
                    ]);
                });
            } catch (UniqueConstraintViolationException $e) {
                if ($attempt >= 2) {
                    throw $e;
                }
            }
        }
    }

    /**
     * What the record claims, best effort and only well-formed values: a quarantined record is
     * untrusted, so nothing here is used for booking.
     *
     * @param  array<string, mixed>  $raw
     * @return array<string, mixed>
     */
    private static function claims(array $raw): array
    {
        $device = is_string($raw['device_payload'] ?? null) && strlen($raw['device_payload']) <= 16384 ? json_decode($raw['device_payload'], true) : null;
        $server = is_string($raw['server_payload'] ?? null) && strlen($raw['server_payload']) <= 16384 ? json_decode($raw['server_payload'], true) : null;
        $device = is_array($device) ? $device : [];
        $server = is_array($server) ? $server : [];
        $uuid = fn ($v) => Protocol::isUuid($v) ? strtolower((string) $v) : null;
        $count = fn ($v) => Protocol::isCount($v) && $v <= PHP_INT_MAX ? (int) $v : null;

        return [
            'tx' => $uuid($device['tx'] ?? $server['tx'] ?? null),
            'server_seq' => $count($server['seq'] ?? null),
            'device_seq' => $count($device['seq'] ?? null),
            'amount' => $count($server['amount'] ?? $device['amount'] ?? null),
            'allocation_uuid' => $uuid($server['allocation'] ?? null),
            'wallet_uuid' => $uuid($server['wallet'] ?? null),
            'device_uuid' => $uuid($device['device'] ?? null),
        ];
    }
}
