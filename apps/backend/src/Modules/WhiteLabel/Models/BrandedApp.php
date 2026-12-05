<?php

declare(strict_types=1);

namespace EventOS\Modules\WhiteLabel\Models;

use EventOS\Modules\Events\Models\Event;
use EventOS\Modules\Tenancy\Models\Branding;
use EventOS\Shared\Models\HasPublicUuid;
use EventOS\Shared\Tenancy\BelongsToOrganization;
use EventOS\Shared\Tenancy\TenantScope;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * A separately published visitor app for one customer (docs/BRANDED-APPS.md). The same Flutter
 * code as the central EventOS app, built with this app's brand: its own name, icon, bundle id
 * and store listing, locked to the organization (or to one event).
 *
 * @property int $id
 * @property string $uuid
 * @property int $organization_id
 * @property int|null $event_id
 * @property string $key
 * @property string $app_name
 * @property string|null $store_name
 * @property string|null $ios_bundle_id
 * @property string|null $android_application_id
 * @property string $publisher
 * @property string $status
 * @property string|null $status_reason
 * @property string|null $icon_path
 * @property string|null $splash_color
 * @property Carbon|null $requested_at
 * @property int|null $requested_by_user_id
 */
class BrandedApp extends Model
{
    use BelongsToOrganization, HasPublicUuid;

    public const DRAFT = 'draft';

    public const REQUESTED = 'requested';

    public const IN_PROGRESS = 'in_progress';

    public const IN_REVIEW = 'in_review';

    public const LIVE = 'live';

    public const SUSPENDED = 'suspended';

    public const RETIRED = 'retired';

    public const PUBLISHERS = ['eventos', 'organization'];

    /** Status changes the Platform Admin may make. */
    public const TRANSITIONS = [
        self::REQUESTED => [self::IN_PROGRESS, self::DRAFT, self::RETIRED],
        self::IN_PROGRESS => [self::IN_REVIEW, self::REQUESTED, self::SUSPENDED, self::RETIRED],
        self::IN_REVIEW => [self::LIVE, self::IN_PROGRESS, self::SUSPENDED, self::RETIRED],
        self::LIVE => [self::IN_PROGRESS, self::SUSPENDED, self::RETIRED],
        self::SUSPENDED => [self::IN_PROGRESS, self::LIVE, self::RETIRED],
        self::DRAFT => [self::RETIRED],
        self::RETIRED => [],
    ];

    /** States in which a built app gets its runtime configuration. */
    public const SERVED = [self::IN_PROGRESS, self::IN_REVIEW, self::LIVE, self::SUSPENDED];

    protected $guarded = ['id', 'uuid', 'organization_id'];

    protected function casts(): array
    {
        return ['requested_at' => 'datetime'];
    }

    /** @return BelongsTo<Event, $this> */
    public function event(): BelongsTo
    {
        // The composite foreign key (organization_id, event_id) keeps the event in the app's own
        // organization, so the relation may also be read outside a tenant (Platform Admin, CI).
        return $this->belongsTo(Event::class)->withoutGlobalScope(TenantScope::class);
    }

    /** @return HasMany<BrandedAppRelease, $this> */
    public function releases(): HasMany
    {
        // Composite foreign key (organization_id, branded_app_id): always the app's own organization.
        return $this->hasMany(BrandedAppRelease::class)->withoutGlobalScope(TenantScope::class);
    }

    public function iconUrl(?Branding $branding): ?string
    {
        return Branding::url($this->icon_path) ?? Branding::url($branding?->app_icon_path);
    }

    /** @return array<string, mixed> */
    public function present(?Branding $branding, bool $withReleases = false): array
    {
        $data = [
            'id' => $this->uuid,
            'key' => $this->key,
            'app_name' => $this->app_name,
            'store_name' => $this->store_name,
            'event' => $this->event_id === null ? null : ['id' => $this->event?->uuid, 'name' => $this->event?->name],
            'scope' => $this->event_id === null ? 'organization' : 'event',
            'publisher' => $this->publisher,
            'status' => $this->status,
            'status_reason' => $this->status_reason,
            'ios_bundle_id' => $this->ios_bundle_id,
            'android_application_id' => $this->android_application_id,
            'icon_url' => $this->iconUrl($branding),
            'has_own_icon' => $this->icon_path !== null,
            'splash_color' => $this->splash_color,
            'requested_at' => $this->requested_at?->toIso8601ZuluString(),
            'created_at' => $this->created_at?->toIso8601ZuluString(),
            'updated_at' => $this->updated_at?->toIso8601ZuluString(),
        ];

        if ($withReleases) {
            $data['releases'] = $this->releases->sortByDesc('id')->map(fn (BrandedAppRelease $r) => $r->present())->values()->all();
        }

        return $data;
    }
}
