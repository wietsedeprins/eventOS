<?php

declare(strict_types=1);

namespace EventOS\Modules\Tenancy\Actions;

use EventOS\Modules\Audit\AuditLogger;
use EventOS\Modules\Tenancy\Enums\OrganizationStatus;
use EventOS\Modules\Tenancy\Models\Organization;
use EventOS\Shared\Exceptions\DomainRuleViolation;
use Illuminate\Support\Facades\DB;

final class ChangeOrganizationStatus
{
    public function __construct(private readonly AuditLogger $audit) {}

    public function handle(Organization $organization, OrganizationStatus $target, ?string $reason): Organization
    {
        return DB::transaction(function () use ($organization, $target, $reason): Organization {
            /** @var Organization $locked */
            $locked = Organization::query()->lockForUpdate()->findOrFail($organization->id);
            $from = $locked->status;

            if (! $from->canTransitionTo($target)) {
                throw new DomainRuleViolation(
                    'invalid_status_transition',
                    "Statuswijziging van '{$from->value}' naar '{$target->value}' is niet toegestaan.",
                );
            }

            $locked->status = $target;
            $locked->status_reason = $reason;
            $locked->status_changed_at = now();
            $locked->save();

            $this->audit->record('organization.status_changed', $locked, [
                'from' => $from->value,
                'to' => $target->value,
                'reason' => $reason,
            ], $locked);

            return $locked;
        });
    }
}
