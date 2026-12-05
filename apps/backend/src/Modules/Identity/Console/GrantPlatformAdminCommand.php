<?php

declare(strict_types=1);

namespace EventOS\Modules\Identity\Console;

use EventOS\Modules\Audit\AuditLogger;
use EventOS\Modules\Identity\Authorization\CredentialRevoker;
use EventOS\Modules\Identity\Models\User;
use Illuminate\Console\Command;

/**
 * The only way to create a Platform Superadmin: shell access to the server is required,
 * the API can never grant this flag.
 */
final class GrantPlatformAdminCommand extends Command
{
    protected $signature = 'eventos:platform-admin {email} {--revoke : Revoke instead of grant}';

    protected $description = 'Grant or revoke Platform Superadmin rights for an existing user';

    public function handle(AuditLogger $audit): int
    {
        $user = User::query()->where('email', mb_strtolower((string) $this->argument('email')))->first();

        if ($user === null) {
            $this->error('User not found.');

            return self::FAILURE;
        }

        $grant = ! $this->option('revoke');
        $user->forceFill(['is_platform_admin' => $grant])->save();

        if (! $grant) {
            app(CredentialRevoker::class)->revokeAll($user);
        }

        $audit->record(
            action: $grant ? 'platform_admin.granted' : 'platform_admin.revoked',
            subject: $user,
            metadata: ['via' => 'console'],
        );

        $this->info($grant ? 'Platform admin granted.' : 'Platform admin revoked.');

        return self::SUCCESS;
    }
}
