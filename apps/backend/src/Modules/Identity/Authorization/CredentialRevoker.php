<?php

declare(strict_types=1);

namespace EventOS\Modules\Identity\Authorization;

use EventOS\Modules\Identity\Models\User;
use Illuminate\Support\Facades\DB;

/** Revokes every way a user is signed in: API tokens and server-side SPA sessions. */
final class CredentialRevoker
{
    /** @return array{tokens: int, sessions: int} */
    public function revokeAll(User $user, ?string $exceptSessionId = null, int|string|null $exceptTokenId = null): array
    {
        $tokens = $user->tokens()
            ->when($exceptTokenId !== null, fn ($q) => $q->whereKeyNot($exceptTokenId))
            ->delete();
        $sessions = 0;

        if (config('session.driver') === 'database') {
            $sessions = DB::table((string) config('session.table', 'sessions'))
                ->where('user_id', $user->id)
                ->when($exceptSessionId !== null, fn ($q) => $q->where('id', '!=', $exceptSessionId))
                ->delete();
        }

        return ['tokens' => $tokens, 'sessions' => $sessions];
    }
}
