<?php

declare(strict_types=1);

namespace EventOS\Modules\Wallet\Models;

use EventOS\Modules\Wallet\Enums\MediumStatus;
use EventOS\Shared\Models\HasPublicUuid;
use EventOS\Shared\Tenancy\BelongsToOrganization;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * @property int $id
 * @property string $uuid
 * @property int $wallet_id
 * @property string $type
 * @property string $identifier_hash
 * @property string|null $secret_encrypted decrypted by the cast
 * @property int|null $visitor_device_id
 * @property MediumStatus $status
 * @property string|null $blocked_reason
 * @property Carbon $linked_at
 * @property Carbon|null $blocked_at
 * @property Carbon|null $replaced_at
 */
class WalletMedium extends Model
{
    use BelongsToOrganization, HasPublicUuid;

    public const TYPE_QR = 'qr';

    protected $table = 'wallet_media';

    protected $guarded = ['id', 'organization_id'];

    protected $hidden = ['secret_encrypted', 'identifier_hash'];

    protected function casts(): array
    {
        return [
            'status' => MediumStatus::class,
            'secret_encrypted' => 'encrypted',
            'linked_at' => 'datetime',
            'blocked_at' => 'datetime',
            'replaced_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<Wallet, $this> */
    public function wallet(): BelongsTo
    {
        return $this->belongsTo(Wallet::class);
    }

    public function isActive(): bool
    {
        return $this->status === MediumStatus::Active;
    }
}
