<?php

declare(strict_types=1);

namespace EventOS\Modules\Wallet;

use EventOS\Modules\Identity\Models\Visitor;
use EventOS\Modules\Wallet\Models\Wallet;
use EventOS\Shared\Tenancy\TenantContext;
use Illuminate\Database\Eloquent\ModelNotFoundException;

/**
 * Route binding for {wallet} on the visitor boundary: the wallet must belong to the
 * authenticated visitor (otherwise 404, never 403) and it binds the tenant context to the
 * wallet's organization, so everything after this point is tenant-scoped again.
 */
final class WalletBinding
{
    public static function resolve(string $value): Wallet
    {
        $visitor = request()->user();
        if (! $visitor instanceof Visitor) {
            throw (new ModelNotFoundException)->setModel(Wallet::class);
        }

        $wallet = Wallet::acrossTenants()
            ->where('uuid', $value)
            ->where('visitor_id', $visitor->id)
            ->with(['organization', 'event.organization.branding', 'accounts'])
            ->firstOrFail();

        app(TenantContext::class)->set($wallet->organization);

        return $wallet;
    }
}
