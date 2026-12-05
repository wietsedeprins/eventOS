<?php

declare(strict_types=1);

namespace EventOS\Modules\Tenancy\Models;

use EventOS\Shared\Branding\Typography;
use EventOS\Shared\Tenancy\BelongsToOrganization;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Storage;

/**
 * White-label branding of an organization (docs/WHITE-LABEL.md). Only validated values.
 *
 * @property int $id
 * @property int $organization_id
 * @property string|null $display_name
 * @property string $primary_color
 * @property string $accent_color
 * @property string $font_family
 * @property string|null $heading_font_family
 * @property string|null $logo_path
 * @property Carbon|null $logo_updated_at
 * @property array<string, string>|null $welcome_title
 * @property array<string, string>|null $welcome_text
 * @property string|null $welcome_image_path
 * @property string|null $app_icon_path
 * @property Carbon|null $app_icon_updated_at
 * @property string|null $email_sender_name
 * @property string|null $email_reply_to
 * @property string|null $email_footer
 */
class Branding extends Model
{
    use BelongsToOrganization;

    public const DEFAULT_PRIMARY = '#4F46E5';

    public const DEFAULT_ACCENT = '#0EA5E9';

    public const LOGO_DISK = 'public';

    /** Fields that need the white_label module (logo, colours and name are always included). */
    public const WHITE_LABEL_FIELDS = ['font_family', 'heading_font_family', 'welcome_title', 'welcome_text', 'email_sender_name', 'email_reply_to', 'email_footer'];

    protected $table = 'organization_brandings';

    protected $fillable = [
        'display_name', 'primary_color', 'accent_color', 'font_family', 'heading_font_family',
        'welcome_title', 'welcome_text', 'email_sender_name', 'email_reply_to', 'email_footer',
    ];

    protected $attributes = [
        'primary_color' => self::DEFAULT_PRIMARY,
        'accent_color' => self::DEFAULT_ACCENT,
        'font_family' => Typography::DEFAULT,
    ];

    protected function casts(): array
    {
        return [
            'logo_updated_at' => 'datetime',
            'app_icon_updated_at' => 'datetime',
            'welcome_title' => 'array',
            'welcome_text' => 'array',
        ];
    }

    public function logoUrl(): ?string
    {
        return self::url($this->logo_path);
    }

    public static function url(?string $path): ?string
    {
        return $path !== null ? Storage::disk(self::LOGO_DISK)->url($path) : null;
    }

    /**
     * Public branding: safe to show to anyone (visitor app, login page of a custom domain).
     *
     * @return array<string, mixed>
     */
    public static function present(?self $branding): array
    {
        return [
            'display_name' => $branding?->display_name,
            'primary_color' => $branding?->primary_color ?? self::DEFAULT_PRIMARY,
            'accent_color' => $branding?->accent_color ?? self::DEFAULT_ACCENT,
            'logo_url' => $branding?->logoUrl(),
            'typography' => Typography::present($branding?->font_family, $branding?->heading_font_family),
            'welcome' => [
                'title' => (object) ($branding?->welcome_title ?? []),
                'text' => (object) ($branding?->welcome_text ?? []),
                'image_url' => self::url($branding?->welcome_image_path),
            ],
            'app_icon_url' => self::url($branding?->app_icon_path),
        ];
    }

    /**
     * Branding for the organization's own managers: public branding plus e-mail settings.
     *
     * @return array<string, mixed>
     */
    public static function presentForManagers(?self $branding): array
    {
        return self::present($branding) + [
            'email' => [
                'sender_name' => $branding?->email_sender_name,
                'reply_to' => $branding?->email_reply_to,
                'footer' => $branding?->email_footer,
            ],
        ];
    }
}
