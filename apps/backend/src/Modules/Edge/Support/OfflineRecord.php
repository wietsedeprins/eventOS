<?php

declare(strict_types=1);

namespace EventOS\Modules\Edge\Support;

use Illuminate\Support\Carbon;

/**
 * One synced record: the POS device's signed payment request plus the local server's signed
 * authorization of it. Parsing only checks shape; signatures and business rules are checked
 * by ProcessSyncBatch.
 */
final class OfflineRecord
{
    /**
     * @param  array<string, mixed>  $device
     * @param  array<string, mixed>  $server
     */
    private function __construct(
        public readonly string $devicePayload,
        public readonly string $deviceSignature,
        public readonly string $serverPayload,
        public readonly string $serverSignature,
        public readonly array $device,
        public readonly array $server,
        public readonly Carbon $requestedAt,
        public readonly Carbon $authorizedAt,
    ) {}

    /** @param  array<string, mixed>  $raw */
    public static function parse(array $raw): ?self
    {
        foreach (['device_payload', 'device_signature', 'server_payload', 'server_signature'] as $field) {
            if (! is_string($raw[$field] ?? null) || $raw[$field] === '' || strlen($raw[$field]) > 16384) {
                return null;
            }
        }
        $device = json_decode($raw['device_payload'], true);
        $server = json_decode($raw['server_payload'], true);
        if (! is_array($device) || ! is_array($server)) {
            return null;
        }

        $ok = ($device['v'] ?? null) === Protocol::VERSION && ($device['type'] ?? null) === 'payment'
            && Protocol::isUuid($device['tx'] ?? null) && Protocol::isUuid($device['event'] ?? null)
            && Protocol::isUuid($device['device'] ?? null) && Protocol::isUuid($device['terminal'] ?? null)
            && Protocol::isCount($device['seq'] ?? null, 1) && Protocol::isHash($device['prev'] ?? null)
            && is_string($device['qr'] ?? null) && Protocol::isCount($device['amount'] ?? null, 1)
            && is_string($device['currency'] ?? null) && is_array($device['lines'] ?? null)
            && ($server['v'] ?? null) === Protocol::VERSION && ($server['type'] ?? null) === 'authorization'
            && Protocol::isUuid($server['tx'] ?? null) && Protocol::isUuid($server['event'] ?? null)
            && Protocol::isUuid($server['server'] ?? null) && Protocol::isCount($server['seq'] ?? null, 1)
            && Protocol::isHash($server['prev'] ?? null) && Protocol::isHash($server['request'] ?? null)
            && Protocol::isUuid($server['allocation'] ?? null) && Protocol::isUuid($server['wallet'] ?? null)
            && Protocol::isCount($server['amount'] ?? null, 1) && Protocol::isCount($server['remaining'] ?? null);
        // Optional (Sprint 7): the staff member signed in on the device, verified by the local server.
        if (array_key_exists('staff', $device) && ! Protocol::isUuid($device['staff'])) {
            return null;
        }
        if (! $ok || ! array_is_list($device['lines']) || $device['lines'] === [] || count($device['lines']) > 50) {
            return null;
        }
        foreach ($device['lines'] as $line) {
            if (! is_array($line) || ! Protocol::isUuid($line['product'] ?? null) || ! Protocol::isUuid($line['price'] ?? null)
                || ! Protocol::isCount($line['qty'] ?? null, 1) || $line['qty'] > 100 || ! Protocol::isCount($line['unit'] ?? null)
                || ! is_string($line['vat'] ?? null) || ! Protocol::isCount($line['deposit'] ?? null)) {
                return null;
            }
        }
        $requestedAt = Protocol::parseTime($device['at'] ?? null);
        $authorizedAt = Protocol::parseTime($server['at'] ?? null);
        if ($requestedAt === null || $authorizedAt === null) {
            return null;
        }

        return new self($raw['device_payload'], $raw['device_signature'], $raw['server_payload'], $raw['server_signature'], $device, $server, $requestedAt, $authorizedAt);
    }

    public function tx(): string
    {
        return $this->device['tx'];
    }

    /** Chain link of the local server's ledger. */
    public function recordHash(): string
    {
        return hash('sha256', $this->serverPayload);
    }

    public function requestHash(): string
    {
        return hash('sha256', $this->devicePayload);
    }
}
