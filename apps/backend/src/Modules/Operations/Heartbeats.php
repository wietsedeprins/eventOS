<?php

declare(strict_types=1);

namespace EventOS\Modules\Operations;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/** Records and reads heartbeats of periodic work. Platform data: no tenant. */
final class Heartbeats
{
    /** @param array<string, scalar|null> $details No personal data, no secrets. */
    public function beat(string $name, array $details = []): void
    {
        DB::table('operations_heartbeats')->upsert(
            [['name' => $name, 'beat_at' => now(), 'details' => json_encode($details), 'created_at' => now(), 'updated_at' => now()]],
            ['name'],
            ['beat_at', 'details', 'updated_at'],
        );
    }

    /** @return array{beat_at: Carbon, details: array<string, mixed>}|null */
    public function last(string $name): ?array
    {
        $row = DB::table('operations_heartbeats')->where('name', $name)->first();

        return $row === null ? null : ['beat_at' => Carbon::parse($row->beat_at), 'details' => (array) json_decode((string) $row->details, true)];
    }
}
