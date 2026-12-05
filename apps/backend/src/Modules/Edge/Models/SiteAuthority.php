<?php

declare(strict_types=1);

namespace EventOS\Modules\Edge\Models;

use EventOS\Shared\Models\HasPublicUuid;
use EventOS\Shared\Tenancy\BelongsToOrganization;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * Per-event certificate authority (P-256). Signs the local server's TLS certificate and the
 * POS devices' client certificates. The private key never leaves the cloud.
 *
 * @property int $id
 * @property string $uuid
 * @property int $event_id
 * @property string $certificate_pem
 * @property string $private_key_encrypted decrypted by the cast
 * @property string $fingerprint
 * @property int $last_serial
 * @property Carbon $expires_at
 */
class SiteAuthority extends Model
{
    use BelongsToOrganization, HasPublicUuid;

    protected $table = 'edge_site_authorities';

    protected $guarded = ['id', 'organization_id'];

    protected $hidden = ['private_key_encrypted'];

    protected function casts(): array
    {
        return ['private_key_encrypted' => 'encrypted', 'last_serial' => 'integer', 'expires_at' => 'datetime'];
    }
}
