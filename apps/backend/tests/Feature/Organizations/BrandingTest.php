<?php

namespace Tests\Feature\Organizations;

use EventOS\Modules\Audit\Models\AuditLog;
use EventOS\Modules\Identity\Authorization\SystemRoles;
use EventOS\Modules\Tenancy\Enums\OrganizationStatus;
use EventOS\Modules\Tenancy\Models\Branding;
use EventOS\Shared\Branding\Typography;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class BrandingTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake(Branding::LOGO_DISK);
    }

    private function png(int $w = 800, int $h = 400): UploadedFile
    {
        $image = imagecreatetruecolor($w, $h);
        imagefill($image, 0, 0, imagecolorallocate($image, 200, 30, 90));
        ob_start();
        imagepng($image);
        $bytes = ob_get_clean();
        // Bytes appended after the image end must not survive re-encoding.
        $bytes .= '<?php echo "pwned"; ?>';

        return UploadedFile::fake()->createWithContent('logo.png', $bytes);
    }

    public function test_every_member_reads_defaults_before_anything_is_configured(): void
    {
        $org = $this->organization();
        $staff = $this->member($org, SystemRoles::STAFF);

        $this->actingAsUser($staff)->getJson($this->orgUrl($org, 'branding'))
            ->assertOk()
            ->assertExactJson(['data' => [
                'display_name' => null, 'primary_color' => '#4F46E5', 'accent_color' => '#0EA5E9', 'logo_url' => null,
                'typography' => Typography::present(null, null),
                'welcome' => ['title' => [], 'text' => [], 'image_url' => null],
                'app_icon_url' => null,
            ]])
            ->assertJsonMissingPath('data.email');
    }

    public function test_admin_configures_colors_and_display_name(): void
    {
        $org = $this->organization();
        $admin = $this->member($org);

        $this->actingAsUser($admin)->patchJson($this->orgUrl($org, 'branding'), [
            'display_name' => 'Zomerfestival', 'primary_color' => '#ff6600', 'accent_color' => '#112233',
        ])->assertOk()->assertJsonPath('data.primary_color', '#FF6600')->assertJsonPath('data.display_name', 'Zomerfestival');

        $this->getJson($this->orgUrl($org))->assertJsonPath('data.branding.primary_color', '#FF6600');
        $this->getJson(self::API.'/me/organizations')->assertJsonPath('data.0.organization.branding.accent_color', '#112233');
        $this->assertDatabaseHas(AuditLog::class, ['action' => 'organization.branding_updated', 'organization_id' => $org->id]);
    }

    public function test_colors_must_be_hex_values(): void
    {
        $org = $this->organization();

        foreach (['red', '#fff', '#12345G', 'url(javascript:alert(1))', '#1234567'] as $bad) {
            $this->actingAsUser($this->member($org))->patchJson($this->orgUrl($org, 'branding'), ['primary_color' => $bad])
                ->assertUnprocessable()->assertJsonPath('errors.primary_color.0', fn ($m) => $m !== null);
        }
    }

    public function test_only_members_with_organization_update_may_change_branding(): void
    {
        $org = $this->organization();

        foreach ([SystemRoles::EVENT_MANAGER, SystemRoles::STAFF] as $role) {
            $user = $this->member($org, $role);
            $this->actingAsUser($user)->patchJson($this->orgUrl($org, 'branding'), ['primary_color' => '#000000'])->assertForbidden();
            $this->postJson($this->orgUrl($org, 'branding/logo'), ['logo' => $this->png()])->assertForbidden();
            $this->deleteJson($this->orgUrl($org, 'branding/logo'))->assertForbidden();
        }

        $this->assertSame(0, Branding::acrossTenants()->count());
    }

    public function test_logo_is_re_encoded_scaled_and_stored_under_the_tenant(): void
    {
        $org = $this->organization();
        $admin = $this->member($org);

        $url = $this->actingAsUser($admin)->postJson($this->orgUrl($org, 'branding/logo'), ['logo' => $this->png()])
            ->assertOk()->json('data.logo_url');

        $branding = Branding::acrossTenants()->where('organization_id', $org->id)->sole();
        $this->assertStringStartsWith("tenants/{$org->uuid}/branding/logo-", $branding->logo_path);
        $this->assertStringEndsWith('.png', $branding->logo_path);
        $this->assertStringContainsString($branding->logo_path, $url);

        $stored = Storage::disk(Branding::LOGO_DISK)->get($branding->logo_path);
        $this->assertStringNotContainsString('pwned', $stored);
        [$w, $h, $type] = getimagesizefromstring($stored);
        $this->assertSame([512, 256, IMAGETYPE_PNG], [$w, $h, $type]);

        // A new upload replaces (and deletes) the previous file.
        $old = $branding->logo_path;
        $this->postJson($this->orgUrl($org, 'branding/logo'), ['logo' => $this->png(100, 100)])->assertOk();
        Storage::disk(Branding::LOGO_DISK)->assertMissing($old);

        $this->deleteJson($this->orgUrl($org, 'branding/logo'))->assertOk()->assertJsonPath('data.logo_url', null);
        $this->assertSame([], Storage::disk(Branding::LOGO_DISK)->allFiles());
        $this->assertDatabaseHas(AuditLog::class, ['action' => 'organization.logo_removed', 'organization_id' => $org->id]);
    }

    public function test_svg_and_disguised_files_are_refused(): void
    {
        $org = $this->organization();
        $this->actingAsUser($this->member($org));

        $svg = UploadedFile::fake()->createWithContent('logo.svg', '<svg xmlns="http://www.w3.org/2000/svg" onload="alert(1)"/>');
        $this->postJson($this->orgUrl($org, 'branding/logo'), ['logo' => $svg])->assertUnprocessable();

        $fakePng = UploadedFile::fake()->createWithContent('logo.png', '<script>alert(1)</script>');
        $this->postJson($this->orgUrl($org, 'branding/logo'), ['logo' => $fakePng])->assertUnprocessable();

        $tooBig = UploadedFile::fake()->create('logo.png', 3000, 'image/png');
        $this->postJson($this->orgUrl($org, 'branding/logo'), ['logo' => $tooBig])->assertUnprocessable();

        $this->assertSame([], Storage::disk(Branding::LOGO_DISK)->allFiles());
    }

    public function test_suspended_organizations_cannot_change_branding(): void
    {
        $org = $this->organization(OrganizationStatus::Suspended);
        $this->actingAsUser($this->member($org));

        $this->getJson($this->orgUrl($org, 'branding'))->assertOk();
        $this->patchJson($this->orgUrl($org, 'branding'), ['primary_color' => '#000000'])->assertForbidden()->assertJsonPath('code', 'organization_suspended');
    }
}
