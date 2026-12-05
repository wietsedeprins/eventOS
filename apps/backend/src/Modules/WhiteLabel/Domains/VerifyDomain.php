<?php

declare(strict_types=1);

namespace EventOS\Modules\WhiteLabel\Domains;

use EventOS\Modules\Audit\AuditLogger;
use EventOS\Modules\WhiteLabel\Models\Domain;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/**
 * Checks the TXT record of a domain claim. Only the organization that proves DNS control gets
 * the hostname; when another organization already verified it, this claim fails.
 */
final class VerifyDomain
{
    public function __construct(private readonly DnsResolver $dns, private readonly AuditLogger $audit) {}

    public function handle(Domain $domain): Domain
    {
        $found = in_array($domain->verification_token, array_map('trim', $this->dns->txt($domain->challengeName())), true);
        $takenElsewhere = Domain::acrossTenants()
            ->where('hostname', $domain->hostname)
            ->where('status', Domain::VERIFIED)
            ->where('id', '!=', $domain->id)
            ->exists();

        $error = match (true) {
            ! $found => 'Het TXT-record '.$domain->challengeName().' met de verificatiecode werd niet gevonden. DNS-wijzigingen kunnen tot enkele uren duren.',
            $takenElsewhere => 'Deze domeinnaam is al in gebruik.',
            default => null,
        };

        try {
            DB::transaction(function () use ($domain, $error): void {
                $domain->forceFill([
                    'status' => $error === null ? Domain::VERIFIED : Domain::FAILED,
                    'verified_at' => $error === null ? now() : null,
                    'last_checked_at' => now(),
                    'last_error' => $error,
                ])->save();
                $this->audit->record($error === null ? 'white_label.domain_verified' : 'white_label.domain_verification_failed', $domain, ['hostname' => $domain->hostname]);
            });
        } catch (QueryException $e) {
            // Unique verified_hostname: another organization verified it at the same moment.
            $domain->refresh();
            $domain->forceFill(['status' => Domain::FAILED, 'verified_at' => null, 'last_checked_at' => now(), 'last_error' => 'Deze domeinnaam is al in gebruik.'])->save();
        }

        CustomDomains::forget($domain->hostname);

        return $domain;
    }
}
