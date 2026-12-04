<?php

declare(strict_types=1);

namespace EventOS\Modules\Tenancy\Actions;

use EventOS\Modules\Audit\AuditLogger;
use EventOS\Modules\Identity\Models\User;
use EventOS\Modules\Tenancy\Models\Membership;
use Illuminate\Support\Facades\DB;

final class RemoveMembership
{
    public function __construct(private readonly AuditLogger $audit) {}

    /** Event assignments of the member are removed by the (organization_id, user_id) cascade. */
    public function handle(Membership $membership, User $actor): void
    {
        DB::transaction(function () use ($membership, $actor): void {
            /** @var Membership $locked */
            $locked = Membership::query()->with(['role', 'user'])->lockForUpdate()->findOrFail($membership->id);

            if ($locked->isAdmin() && $locked->isActive()) {
                LastAdminGuard::ensureAnotherActiveAdmin($locked);
            }

            $self = $locked->user_id === $actor->id;
            $locked->delete();

            $this->audit->record($self ? 'member.left' : 'member.removed', $locked, [
                'user' => $locked->user->uuid,
                'role' => $locked->role->key,
            ]);
        });
    }
}
