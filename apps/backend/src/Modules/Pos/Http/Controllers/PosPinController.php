<?php

declare(strict_types=1);

namespace EventOS\Modules\Pos\Http\Controllers;

use EventOS\Modules\Audit\AuditLogger;
use EventOS\Modules\Identity\Models\User;
use EventOS\Modules\Pos\Http\Requests\SetPosPinRequest;
use EventOS\Modules\Pos\Support\PosPin;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * The signed-in user sets or removes their own kassa-PIN. The PIN itself is never stored or
 * logged; the bcrypt hash goes into the signed edge config of local servers for the terminals
 * the user may work (PosAccess), so a changed or removed PIN reaches them with the next sync.
 */
final class PosPinController
{
    public function update(SetPosPinRequest $request, AuditLogger $audit): Response
    {
        /** @var User $user */
        $user = $request->user();
        $user->forceFill(['pos_pin_hash' => PosPin::hash($request->string('pin')->value()), 'pos_pin_changed_at' => now()])->save();
        $audit->record('pos.pin_changed', $user, [], false);

        return response()->noContent();
    }

    public function destroy(Request $request, AuditLogger $audit): Response
    {
        /** @var User $user */
        $user = $request->user();
        $user->forceFill(['pos_pin_hash' => null, 'pos_pin_changed_at' => now()])->save();
        $audit->record('pos.pin_removed', $user, [], false);

        return response()->noContent();
    }
}
