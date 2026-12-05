<?php

declare(strict_types=1);

namespace EventOS\Modules\Identity\Http\Controllers\Visitor;

use EventOS\Modules\Audit\AuditLogger;
use EventOS\Modules\Identity\Authorization\VisitorTokenIssuer;
use EventOS\Modules\Identity\Http\Resources\VisitorResource;
use EventOS\Modules\Identity\Models\Visitor;
use EventOS\Modules\Identity\Models\VisitorDevice;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Password;
use Illuminate\Validation\ValidationException;

final class VisitorProfileController
{
    public function __construct(
        private readonly AuditLogger $audit,
        private readonly VisitorTokenIssuer $tokens,
    ) {}

    public function show(Request $request): VisitorResource
    {
        return VisitorResource::make($request->user());
    }

    /** Name and language. The e-mail address is the login and cannot be changed here. */
    public function update(Request $request): VisitorResource
    {
        /** @var Visitor $visitor */
        $visitor = $request->user();
        $data = $request->validate([
            'name' => ['sometimes', 'string', 'min:2', 'max:120'],
            'locale' => ['sometimes', 'string', Rule::in(['nl', 'fr', 'en', 'de'])],
        ]);

        $original = $visitor->getOriginal();
        $visitor->fill($data)->save();

        if ($visitor->wasChanged()) {
            $this->audit->record('visitor.profile_updated', $visitor, AuditLogger::diff($original, $visitor), false, $visitor);
        }

        return VisitorResource::make($visitor);
    }

    /** Changes the password and signs every OTHER installation out. */
    public function changePassword(Request $request): JsonResponse
    {
        /** @var Visitor $visitor */
        $visitor = $request->user();
        $data = $request->validate([
            'current_password' => ['required', 'string'],
            'password' => ['required', 'string', 'confirmed', 'different:current_password', Password::defaults()],
        ]);

        if (! Hash::check($data['current_password'], $visitor->password)) {
            throw ValidationException::withMessages(['current_password' => 'Het huidige wachtwoord is niet correct.']);
        }

        $visitor->forceFill(['password' => $data['password']])->save();
        $this->tokens->revokeAll($visitor, $request->attributes->get('visitor_device'));
        $this->audit->record('visitor.password_changed', $visitor, [], false, $visitor);

        return response()->json(['message' => 'Je wachtwoord is gewijzigd. Andere toestellen zijn afgemeld.']);
    }

    /** Installations that are signed in, so a lost phone can be signed out from another one. */
    public function devices(Request $request): JsonResponse
    {
        /** @var Visitor $visitor */
        $visitor = $request->user();
        /** @var VisitorDevice $current */
        $current = $request->attributes->get('visitor_device');

        return response()->json([
            'data' => $visitor->devices()->whereNull('revoked_at')->orderByDesc('last_seen_at')->get()->map(fn (VisitorDevice $d) => [
                'id' => $d->uuid,
                'name' => $d->name,
                'platform' => $d->platform,
                'app_version' => $d->app_version,
                'last_seen_at' => $d->last_seen_at?->toIso8601ZuluString(),
                'created_at' => $d->created_at->toIso8601ZuluString(),
                'current' => $d->is($current),
            ]),
        ]);
    }

    public function revokeDevice(Request $request, string $device): Response
    {
        /** @var Visitor $visitor */
        $visitor = $request->user();
        $record = $visitor->devices()->where('uuid', $device)->whereNull('revoked_at')->firstOrFail();

        $this->tokens->revokeDevice($record->setRelation('visitor', $visitor));
        $this->audit->record('visitor.device_revoked', $visitor, ['device' => $record->uuid], false, $visitor);

        return response()->noContent();
    }
}
