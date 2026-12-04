<?php

declare(strict_types=1);

namespace EventOS\Modules\Identity\Console;

use EventOS\Modules\Identity\Authorization\RoleSynchronizer;
use Illuminate\Console\Command;

final class SyncRolesCommand extends Command
{
    protected $signature = 'eventos:sync-roles';

    protected $description = 'Sync code-defined permissions and system roles to the database';

    public function handle(RoleSynchronizer $synchronizer): int
    {
        $synchronizer->sync();
        $this->info('Permissions and system roles synced.');

        return self::SUCCESS;
    }
}
