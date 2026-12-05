<?php

declare(strict_types=1);

namespace EventOS\Modules\Edge\Models;

use EventOS\Modules\Events\Models\Event;
use EventOS\Shared\Tenancy\BelongsToOrganization;
use Illuminate\Database\Eloquent\Model;

/**
 * Risk limits of offline payments for one event (docs/OFFLINE-PROTOCOL.md §7). Defaults come
 * from config('eventos.edge.policy'); the row only exists once an organizer changed them.
 *
 * @property int $event_id
 * @property int $max_transaction_amount per payment
 * @property int $wallet_allocation_amount max offline budget per wallet held by local servers
 * @property int $max_wallet_unsynced_amount per wallet, authorized but not yet confirmed by the cloud
 * @property int $max_terminal_unsynced_amount per terminal, authorized but not yet confirmed by the cloud
 * @property int $allocation_ttl_minutes lifetime of an allocation
 * @property int $max_offline_minutes the local server stops authorizing after this long without cloud contact
 * @property int $clock_skew_seconds allowed difference between POS and local server clocks
 */
class OfflinePolicy extends Model
{
    use BelongsToOrganization;

    public const FIELDS = [
        'max_transaction_amount', 'wallet_allocation_amount', 'max_wallet_unsynced_amount',
        'max_terminal_unsynced_amount', 'allocation_ttl_minutes', 'max_offline_minutes', 'clock_skew_seconds',
    ];

    protected $guarded = ['id', 'organization_id'];

    protected function casts(): array
    {
        return array_fill_keys(self::FIELDS, 'integer');
    }

    public static function for(Event $event): self
    {
        /** @var self|null $policy */
        $policy = self::query()->where('event_id', $event->id)->first();

        return $policy ?? new self(['event_id' => $event->id] + self::defaults());
    }

    /** @return array<string, int> */
    public static function defaults(): array
    {
        return array_map('intval', array_intersect_key((array) config('eventos.edge.policy'), array_flip(self::FIELDS)));
    }

    /** @return array<string, int> */
    public function limits(): array
    {
        return array_map('intval', $this->only(self::FIELDS));
    }
}
