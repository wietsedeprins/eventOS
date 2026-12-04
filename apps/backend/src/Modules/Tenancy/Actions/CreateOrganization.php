<?php

declare(strict_types=1);

namespace EventOS\Modules\Tenancy\Actions;

use EventOS\Modules\Audit\AuditLogger;
use EventOS\Modules\Identity\Authorization\SystemRoles;
use EventOS\Modules\Identity\Models\Role;
use EventOS\Modules\Identity\Models\User;
use EventOS\Modules\Tenancy\Enums\MembershipStatus;
use EventOS\Modules\Tenancy\Enums\OrganizationStatus;
use EventOS\Modules\Tenancy\Events\OrganizationCreated;
use EventOS\Modules\Tenancy\Models\Membership;
use EventOS\Modules\Tenancy\Models\Organization;
use EventOS\Shared\Tenancy\TenantContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final class CreateOrganization
{
    public function __construct(
        private readonly AuditLogger $audit,
        private readonly TenantContext $tenant,
    ) {}

    /**
     * @param  array<string, mixed>  $attributes  validated organization attributes
     * @param  User|null  $owner  becomes Organisatiebeheerder (null when a platform admin creates it for an invitee)
     */
    public function handle(array $attributes, User $creator, ?User $owner = null): Organization
    {
        return DB::transaction(function () use ($attributes, $creator, $owner): Organization {
            $organization = new Organization($attributes);
            $organization->slug = $this->uniqueSlug($attributes['slug'] ?? null, (string) $attributes['name']);
            $organization->default_currency ??= 'EUR';
            $organization->default_timezone ??= 'Europe/Brussels';
            $organization->default_locale ??= 'nl';
            $organization->status = OrganizationStatus::Pending;
            $organization->status_changed_at = now();
            $organization->created_by_user_id = $creator->id;
            $organization->save();

            $this->tenant->runAs($organization, function () use ($organization, $creator, $owner): void {
                if ($owner !== null) {
                    Membership::query()->create([
                        'user_id' => $owner->id,
                        'role_id' => Role::findByKey(SystemRoles::ORGANIZATION_ADMIN)->id,
                        'status' => MembershipStatus::Active,
                        'joined_at' => now(),
                    ]);
                }

                event(new OrganizationCreated($organization));

                $this->audit->record('organization.created', $organization, [
                    'name' => $organization->name,
                    'slug' => $organization->slug,
                ], $organization, $creator);
            });

            return $organization;
        });
    }

    private function uniqueSlug(?string $requested, string $name): string
    {
        $base = Str::limit(Str::slug($requested ?: $name), 50, '') ?: 'organisatie';
        $slug = $base;

        while (Organization::query()->where('slug', $slug)->exists()) {
            $slug = $base.'-'.Str::lower(Str::random(5));
        }

        return $slug;
    }
}
