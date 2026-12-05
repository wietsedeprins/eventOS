<?php

declare(strict_types=1);

namespace EventOS\Modules\Operations\Console;

use EventOS\Modules\Operations\Heartbeats;
use Illuminate\Console\Command;

/**
 * `php artisan eventos:ops:heartbeat backup --detail=size_bytes=123` – called by the scheduler
 * every minute and by infra/scripts/backup.sh after a verified back-up.
 */
final class HeartbeatCommand extends Command
{
    protected $signature = 'eventos:ops:heartbeat {name : scheduler|backup|restore_test} {--detail=* : key=value, no personal data}';

    protected $description = 'Record that periodic work completed';

    public function handle(Heartbeats $heartbeats): int
    {
        $name = (string) $this->argument('name');
        if (! in_array($name, ['scheduler', 'backup', 'restore_test'], true)) {
            $this->error("Unknown heartbeat {$name}.");

            return self::INVALID;
        }

        $details = [];
        foreach ((array) $this->option('detail') as $pair) {
            [$key, $value] = array_pad(explode('=', (string) $pair, 2), 2, '');
            if (preg_match('/^[a-z_]{1,40}$/', $key) === 1) {
                $details[$key] = mb_substr($value, 0, 200);
            }
        }

        $heartbeats->beat($name, $details);

        return self::SUCCESS;
    }
}
