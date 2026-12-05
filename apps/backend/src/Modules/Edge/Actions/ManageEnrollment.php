<?php

declare(strict_types=1);

namespace EventOS\Modules\Edge\Actions;

use EventOS\Modules\Audit\AuditLogger;
use EventOS\Modules\Edge\Models\LocalServer;
use EventOS\Modules\Edge\Models\OfflinePolicy;
use EventOS\Modules\Edge\Models\PosDevice;
use EventOS\Modules\Edge\Support\CertificateAuthority;
use EventOS\Modules\Edge\Support\EnrollmentCode;
use EventOS\Modules\Edge\Support\SignedDocument;
use EventOS\Modules\Events\Models\Event;
use EventOS\Modules\Identity\Models\User;
use EventOS\Modules\Pos\Models\Terminal;
use EventOS\Modules\Tenancy\Models\Organization;
use EventOS\Shared\Exceptions\DomainRuleViolation;
use EventOS\Shared\Tenancy\TenantContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Registration and enrollment of local servers and POS devices (docs/OFFLINE-PROTOCOL.md §3).
 *
 *  1. an organizer registers a server/device → one-time code (15 min, stored as a hash);
 *  2. the server/device generates its own P-256 key and sends a CSR with the code;
 *  3. the site CA signs a certificate; the code is consumed (single use).
 * POS devices enroll through their local server, which forwards the CSR.
 */
final class ManageEnrollment
{
    public function __construct(
        private readonly CertificateAuthority $ca,
        private readonly SignedDocument $documents,
        private readonly AuditLogger $audit,
        private readonly TenantContext $tenant,
    ) {}

    /** @return array{server: LocalServer, code: string} */
    public function registerServer(Event $event, string $name, User $user): array
    {
        $code = EnrollmentCode::generate();
        $server = LocalServer::query()->create([
            'event_id' => $event->id,
            'name' => $name,
            'enrollment_code_hash' => EnrollmentCode::hash($code),
            'enrollment_expires_at' => now()->addMinutes((int) config('eventos.edge.enrollment_code_minutes')),
            'created_by_user_id' => $user->id,
        ]);
        $this->ca->forEvent($event);
        $this->audit->record('local_server.registered', $server, ['event' => $event->uuid, 'name' => $name], null, $user);

        return ['server' => $server, 'code' => $code];
    }

    /**
     * Called by the local server itself (no user, no tenant yet).
     *
     * @param  list<string>  $hostnames
     * @return array<string, mixed>
     */
    public function enrollServer(string $code, string $csr, array $hostnames, ?string $version): array
    {
        $server = LocalServer::acrossTenants()->where('enrollment_code_hash', EnrollmentCode::hash($code))->first();
        if ($server === null || $server->status !== LocalServer::PENDING || $server->enrollment_expires_at?->isPast() !== false) {
            throw new DomainRuleViolation('invalid_enrollment_code', 'Deze registratiecode is ongeldig, verlopen of al gebruikt.', 422);
        }
        foreach ($hostnames as $host) {
            if (! CertificateAuthority::validHostname($host)) {
                throw new DomainRuleViolation('invalid_hostname', 'Enkel lokale hostnamen en privé-IP-adressen zijn toegelaten.', 422, ['hostname' => $host]);
            }
        }

        /** @var Organization $organization */
        $organization = Organization::query()->findOrFail($server->organization_id);

        return $this->tenant->runAs($organization, function () use ($server, $csr, $hostnames, $version): array {
            /** @var Event $event */
            $event = Event::query()->findOrFail($server->event_id);
            $authority = $this->ca->forEvent($event);
            $issued = $this->ca->issue($authority, $csr, CertificateAuthority::SERVER, (int) config('eventos.edge.server_certificate_days'), $hostnames);
            $token = 'eosls_'.Str::random(48);

            $claimed = DB::transaction(function () use ($server, $issued, $hostnames, $version, $token): bool {
                /** @var LocalServer $locked */
                $locked = LocalServer::query()->whereKey($server->id)->lockForUpdate()->firstOrFail();
                if ($locked->status !== LocalServer::PENDING) {
                    return false; // code used concurrently
                }
                $locked->forceFill([
                    'status' => LocalServer::ACTIVE,
                    'enrollment_code_hash' => null,
                    'enrollment_expires_at' => null,
                    'token_hash' => hash('sha256', $token),
                    'certificate_pem' => $issued['certificate'],
                    'certificate_fingerprint' => $issued['fingerprint'],
                    'public_key_pem' => $issued['public_key'],
                    'hostnames' => $hostnames,
                    'software_version' => $version,
                    'enrolled_at' => now(),
                ])->save();

                return true;
            });
            if (! $claimed) {
                throw new DomainRuleViolation('invalid_enrollment_code', 'Deze registratiecode is ongeldig, verlopen of al gebruikt.', 422);
            }
            $this->audit->record('local_server.enrolled', $server, ['hostnames' => $hostnames, 'fingerprint' => $issued['fingerprint']], null, null);

            return [
                'server' => $server->uuid,
                'event' => $event->uuid,
                'organization' => $this->tenant->organization()->uuid,
                'token' => $token,
                'certificate' => $issued['certificate'],
                'ca_certificate' => $authority->certificate_pem,
                'platform_public_key' => $this->documents->publicKey(),
                'platform_key_id' => $this->documents->keyId(),
                'policy' => OfflinePolicy::for($event)->limits(),
            ];
        });
    }

    /** @return array{device: PosDevice, code: string, ca_certificate: string} */
    public function registerDevice(Event $event, Terminal $terminal, string $name, User $user): array
    {
        $code = EnrollmentCode::generate();
        $device = PosDevice::query()->create([
            'event_id' => $event->id,
            'terminal_id' => $terminal->id,
            'name' => $name,
            'enrollment_code_hash' => EnrollmentCode::hash($code),
            'enrollment_expires_at' => now()->addMinutes((int) config('eventos.edge.enrollment_code_minutes')),
            'created_by_user_id' => $user->id,
        ]);
        $authority = $this->ca->forEvent($event);
        $this->audit->record('pos_device.registered', $device, ['terminal' => $terminal->uuid, 'name' => $name], null, $user);

        return ['device' => $device, 'code' => $code, 'ca_certificate' => $authority->certificate_pem];
    }

    /** Forwarded by a local server for a device on its LAN. @return array<string, mixed> */
    public function enrollDevice(LocalServer $server, string $code, string $csr): array
    {
        /** @var PosDevice|null $device */
        $device = PosDevice::query()->where('enrollment_code_hash', EnrollmentCode::hash($code))->first();
        if ($device === null || $device->event_id !== $server->event_id || $device->status !== PosDevice::PENDING || $device->enrollment_expires_at?->isPast() !== false) {
            throw new DomainRuleViolation('invalid_enrollment_code', 'Deze registratiecode is ongeldig, verlopen of al gebruikt.', 422);
        }
        /** @var Event $event */
        $event = Event::query()->findOrFail($server->event_id);
        $authority = $this->ca->forEvent($event);
        $issued = $this->ca->issue($authority, $csr, CertificateAuthority::CLIENT, (int) config('eventos.edge.device_certificate_days'));

        $claimed = DB::transaction(function () use ($device, $server, $issued): bool {
            /** @var PosDevice $locked */
            $locked = PosDevice::query()->whereKey($device->id)->lockForUpdate()->firstOrFail();
            if ($locked->status !== PosDevice::PENDING) {
                return false;
            }
            $locked->forceFill([
                'status' => PosDevice::ACTIVE,
                'local_server_id' => $server->id,
                'enrollment_code_hash' => null,
                'enrollment_expires_at' => null,
                'certificate_pem' => $issued['certificate'],
                'certificate_fingerprint' => $issued['fingerprint'],
                'public_key_pem' => $issued['public_key'],
                'enrolled_at' => now(),
            ])->save();

            return true;
        });
        if (! $claimed) {
            throw new DomainRuleViolation('invalid_enrollment_code', 'Deze registratiecode is ongeldig, verlopen of al gebruikt.', 422);
        }
        $this->audit->record('pos_device.enrolled', $device, ['local_server' => $server->uuid, 'fingerprint' => $issued['fingerprint']], null, null);
        /** @var Terminal $terminal */
        $terminal = Terminal::query()->findOrFail($device->terminal_id);

        return [
            'device' => $device->uuid,
            'terminal' => $terminal->uuid,
            'name' => $device->name,
            'certificate' => $issued['certificate'],
            'certificate_fingerprint' => $issued['fingerprint'],
            'public_key' => $issued['public_key'],
            'ca_certificate' => $authority->certificate_pem,
        ];
    }

    public function revokeServer(LocalServer $server, User $user): LocalServer
    {
        if ($server->status !== LocalServer::REVOKED) {
            $server->forceFill(['status' => LocalServer::REVOKED, 'token_hash' => null, 'enrollment_code_hash' => null, 'revoked_at' => now(), 'revoked_by_user_id' => $user->id])->save();
            $this->audit->record('local_server.revoked', $server, [], null, $user);
        }

        return $server;
    }

    public function revokeDevice(PosDevice $device, User $user): PosDevice
    {
        if ($device->status !== PosDevice::REVOKED) {
            $device->forceFill(['status' => PosDevice::REVOKED, 'enrollment_code_hash' => null, 'revoked_at' => now(), 'revoked_by_user_id' => $user->id])->save();
            $this->audit->record('pos_device.revoked', $device, [], null, $user);
        }

        return $device;
    }
}
