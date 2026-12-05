<?php

declare(strict_types=1);

namespace EventOS\Modules\Tenancy\Models;

use EventOS\Shared\Tenancy\BelongsToOrganization;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Storage;

/**
 * @property int $id
 * @property int $organization_id
 * @property string|null $display_name
 * @property string $primary_color
 * @property string $accent_color
 * @property string|null $logo_path
 * @property Carbon|null $logo_updated_at
 */
class Branding extends Model
{
    use BelongsToOrganization;

    public const DEFAULT_PRIMARY = '#4F46E5';

    public const DEFAULT_ACCENT = '#0EA5E9';

    public const LOGO_DISK = 'public';

    protected $table = 'organization_brandings';

    protected $fillable = ['display_name', 'primary_color', 'accent_color'];

    protected $attributes = [
        'primary_color' => self::DEFAULT_PRIMARY,
        'accent_color' => self::DEFAULT_ACCENT,
    ];

    protected function casts(): array
    {
        return ['logo_updated_at' => 'datetime'];
    }

    public function logoUrl(): ?string
    {
        return $this->logo_path !== null ? Storage::disk(self::LOGO_DISK)->url($this->logo_path) : null;
    }

    /** @return array{display_name: string|null, primary_color: string, accent_color: string, logo_url: string|null} */
    public static function present(?self $branding): array
    {
        return [
            'display_name' => $branding?->display_name,
            'primary_color' => $branding?->primary_color ?? self::DEFAULT_PRIMARY,
            'accent_color' => $branding?->accent_color ?? self::DEFAULT_ACCENT,
            'logo_url' => $branding?->logoUrl(),
        ];
    }
}
