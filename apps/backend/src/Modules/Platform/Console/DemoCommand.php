<?php

declare(strict_types=1);

namespace EventOS\Modules\Platform\Console;

use Database\Seeders\DemoSeeder;
use EventOS\Modules\Tenancy\Models\Organization;
use Illuminate\Console\Command;

/** Loads the demo organization. Refuses to run in production. */
final class DemoCommand extends Command
{
    protected $signature = 'eventos:demo';

    protected $description = 'Load demo data: a demo organization with branding, team and events (not in production)';

    public function handle(): int
    {
        if ($this->laravel->isProduction()) {
            $this->error('Demo data is never loaded in production.');

            return self::FAILURE;
        }

        if (Organization::query()->where('slug', DemoSeeder::ORGANIZATION_SLUG)->exists()) {
            $this->warn('Demo data is already loaded. Use `php artisan migrate:fresh` and run this command again to reset it.');

            return self::SUCCESS;
        }

        $this->call('db:seed', ['--class' => DemoSeeder::class, '--force' => true]);

        $this->newLine();
        $this->info('Demo data loaded. Every account uses the password: '.DemoSeeder::PASSWORD);
        $this->table(['Role', 'E-mail', 'App'], [
            ['Platform Superadmin', DemoSeeder::ACCOUNTS['platform'], 'Platform Admin'],
            ['Organisatiebeheerder (Zomerklanken)', DemoSeeder::ACCOUNTS['organization_admin'], 'Organizer Portal'],
            ['Eventmanager (Zomerklanken)', DemoSeeder::ACCOUNTS['event_manager'], 'Organizer Portal'],
            ['Medewerker (Zomerklanken)', DemoSeeder::ACCOUNTS['staff'], 'Organizer Portal'],
            ['Organisatiebeheerder (Stadsfeesten Noord)', DemoSeeder::ACCOUNTS['other_organization'], 'Organizer Portal'],
            ['Bezoeker (wallet Zomerklanken Festival)', DemoSeeder::ACCOUNTS['visitor'], 'Visitor App'],
        ]);

        return self::SUCCESS;
    }
}
