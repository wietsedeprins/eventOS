<?php

namespace Tests\Feature\WhiteLabel;

use EventOS\Modules\Billing\Actions\ChangeSubscription;
use EventOS\Modules\Billing\Models\Plan;
use EventOS\Modules\Identity\Models\User;
use EventOS\Modules\Tenancy\Models\Organization;
use EventOS\Modules\WhiteLabel\Domains\DnsResolver;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

abstract class WhiteLabelTestCase extends TestCase
{
    /** @var array<string, list<string>> TXT records the fake DNS answers with */
    protected array $dns = [];

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('public');
        $this->app->instance(DnsResolver::class, new class($this->dns) implements DnsResolver
        {
            public function __construct(private array &$records) {}

            public function txt(string $name): array
            {
                return $this->records[$name] ?? [];
            }
        });
    }

    /** Subscribe $org to a plan with exactly these modules. */
    protected function withModules(Organization $org, array $modules): void
    {
        $plan = Plan::query()->create([
            'key' => 'test_'.uniqid(), 'name' => 'Test', 'price_monthly' => 1000, 'currency' => 'EUR',
            'trial_days' => 0, 'limits' => [], 'modules' => $modules, 'is_active' => true,
        ]);
        app(ChangeSubscription::class)->handle($org, $plan);
    }

    protected function platformAdmin(): User
    {
        return User::factory()->platformAdmin()->create();
    }

    protected function image(int $w, int $h, string $name = 'icon.png'): UploadedFile
    {
        $image = imagecreatetruecolor($w, $h);
        imagesavealpha($image, true);
        imagefill($image, 0, 0, imagecolorallocatealpha($image, 20, 120, 200, 40));
        ob_start();
        imagepng($image);

        return UploadedFile::fake()->createWithContent($name, (string) ob_get_clean());
    }
}
