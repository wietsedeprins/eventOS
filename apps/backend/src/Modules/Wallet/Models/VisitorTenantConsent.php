<?php

declare(strict_types=1);

namespace EventOS\Modules\Wallet\Models;

use EventOS\Shared\Tenancy\BelongsToOrganization;
use Illuminate\Database\Eloquent\Model;

/**
 * Records that a visitor shared their identity with an organization (by choosing one of its events).
 *
 * @property int $visitor_id
 * @property string $terms_version
 */
class VisitorTenantConsent extends Model
{
    use BelongsToOrganization;

    protected $guarded = ['id', 'organization_id'];

    protected function casts(): array
    {
        return ['marketing' => 'boolean', 'granted_at' => 'datetime', 'revoked_at' => 'datetime'];
    }
}
