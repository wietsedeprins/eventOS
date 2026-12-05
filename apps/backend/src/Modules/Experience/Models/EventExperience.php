<?php

declare(strict_types=1);

namespace EventOS\Modules\Experience\Models;

use EventOS\Modules\Events\Models\Event;
use EventOS\Shared\Tenancy\BelongsToOrganization;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

/**
 * App settings of an event: languages, branding (overrides the organization's), contact
 * details, and the content version the visitor app syncs on.
 *
 * @property int $id
 * @property int $event_id
 * @property string $default_locale
 * @property list<string> $locales
 * @property string|null $primary_color
 * @property string|null $accent_color
 * @property string|null $logo_path
 * @property string|null $font_family
 * @property string|null $heading_font_family
 * @property array<string, string>|null $welcome_title
 * @property array<string, string>|null $welcome_text
 * @property string|null $welcome_image_path
 * @property array<string, mixed>|null $contact
 * @property int $content_version
 * @property Carbon|null $content_updated_at
 */
class EventExperience extends Model
{
    use BelongsToOrganization;

    /** Languages the platform supports for visitor content. */
    public const SUPPORTED_LOCALES = ['nl', 'en', 'fr', 'de'];

    protected $guarded = ['id', 'organization_id'];

    protected $attributes = ['default_locale' => 'nl', 'locales' => '["nl"]', 'content_version' => 1];

    protected function casts(): array
    {
        return ['locales' => 'array', 'contact' => 'array', 'welcome_title' => 'array', 'welcome_text' => 'array', 'content_version' => 'integer', 'content_updated_at' => 'datetime'];
    }

    /** The settings row of an event (created with defaults on first use). */
    public static function for(Event $event): self
    {
        return self::query()->firstOrCreate(['event_id' => $event->id]);
    }

    /**
     * Raise the content version: the visitor app's next sync downloads the new content.
     * Call inside the transaction of the change.
     */
    public static function bump(Event $event): void
    {
        $settings = self::for($event);
        self::query()->whereKey($settings->id)->update([
            'content_version' => DB::raw('content_version + 1'),
            'content_updated_at' => now(),
        ]);
    }

    public function welcomeImageUrl(): ?string
    {
        return $this->welcome_image_path !== null ? Storage::disk('public')->url($this->welcome_image_path) : null;
    }

    public function logoUrl(): ?string
    {
        return $this->logo_path !== null ? Storage::disk('public')->url($this->logo_path) : null;
    }
}
