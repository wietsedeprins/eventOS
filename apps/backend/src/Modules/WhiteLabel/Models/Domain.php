<?php

declare(strict_types=1);

namespace EventOS\Modules\WhiteLabel\Models;

use EventOS\Shared\Models\HasPublicUuid;
use EventOS\Shared\Tenancy\BelongsToOrganization;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * A custom hostname of an organization (docs/WHITE-LABEL.md §4): the organizer portal or the
 * visitor web on the customer's own domain, after DNS proof of control.
 *
 * @property int $id
 * @property string $uuid
 * @property int $organization_id
 * @property string $hostname
 * @property string $purpose
 * @property string $status
 * @property string $verification_token
 * @property Carbon|null $verified_at
 * @property Carbon|null $last_checked_at
 * @property string|null $last_error
 * @property string|null $disabled_reason
 */
class Domain extends Model
{
    use BelongsToOrganization, HasPublicUuid;

    public const PURPOSES = ['portal', 'visitor_web'];

    public const PENDING = 'pending';

    public const VERIFIED = 'verified';

    public const FAILED = 'failed';

    public const DISABLED = 'disabled';

    /** Maximum domains per organization. */
    public const MAX_PER_ORGANIZATION = 5;

    /** DNS record the customer creates: TXT _eventos-challenge.<hostname> = <token>. */
    public const CHALLENGE_PREFIX = '_eventos-challenge.';

    protected $table = 'organization_domains';

    protected $guarded = ['id', 'uuid', 'organization_id'];

    protected $hidden = ['verified_hostname'];

    protected function casts(): array
    {
        return ['verified_at' => 'datetime', 'last_checked_at' => 'datetime'];
    }

    public function challengeName(): string
    {
        return self::CHALLENGE_PREFIX.$this->hostname;
    }

    /** @return array<string, mixed> */
    public function present(): array
    {
        return [
            'id' => $this->uuid,
            'hostname' => $this->hostname,
            'purpose' => $this->purpose,
            'status' => $this->status,
            'verification' => [
                'type' => 'TXT',
                'name' => $this->challengeName(),
                'value' => $this->verification_token,
            ],
            'cname_target' => config('eventos.white_label.cname_target'),
            'verified_at' => $this->verified_at?->toIso8601ZuluString(),
            'last_checked_at' => $this->last_checked_at?->toIso8601ZuluString(),
            'last_error' => $this->last_error,
            'disabled_reason' => $this->disabled_reason,
            'created_at' => $this->created_at?->toIso8601ZuluString(),
        ];
    }
}
