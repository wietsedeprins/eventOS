<?php

declare(strict_types=1);

namespace EventOS\Modules\Experience\Support;

use EventOS\Modules\Events\Models\Event;
use EventOS\Modules\Experience\Models\Artist;
use EventOS\Modules\Experience\Models\EventExperience;
use EventOS\Modules\Experience\Models\FaqItem;
use EventOS\Modules\Experience\Models\InfoPage;
use EventOS\Modules\Experience\Models\NewsPost;
use EventOS\Modules\Experience\Models\Performance;
use EventOS\Modules\Experience\Models\PushNotification;
use EventOS\Modules\Experience\Models\Stage;
use EventOS\Modules\Tenancy\Models\Branding;
use EventOS\Shared\Branding\Typography;

/**
 * JSON shape of the experience content, shared by the organizer API and the public bundle.
 * Translatable fields are returned with all their translations.
 */
final class Presenter
{
    /** @return array<string, mixed> */
    public static function settings(EventExperience $s, ?Branding $organizationBranding): array
    {
        return [
            'default_locale' => $s->default_locale,
            'locales' => $s->locales,
            'branding' => self::branding($s, $organizationBranding),
            'event_branding' => [
                'primary_color' => $s->primary_color,
                'accent_color' => $s->accent_color,
                'logo_url' => $s->logoUrl(),
                'font_family' => $s->font_family,
                'heading_font_family' => $s->heading_font_family,
                'welcome_title' => (object) ($s->welcome_title ?? []),
                'welcome_text' => (object) ($s->welcome_text ?? []),
                'welcome_image_url' => $s->welcomeImageUrl(),
            ],
            'contact' => self::contact($s->contact),
            'content_version' => $s->content_version,
            'content_updated_at' => $s->content_updated_at?->toIso8601ZuluString(),
        ];
    }

    /**
     * Effective branding: each field of the event's own branding, else the organization's.
     *
     * @return array<string, mixed>
     */
    public static function branding(?EventExperience $s, ?Branding $organizationBranding): array
    {
        $org = Branding::present($organizationBranding);

        return [
            'display_name' => $org['display_name'],
            'primary_color' => $s?->primary_color ?? $org['primary_color'],
            'accent_color' => $s?->accent_color ?? $org['accent_color'],
            'logo_url' => $s?->logoUrl() ?? $org['logo_url'],
            'typography' => $s?->font_family !== null || $s?->heading_font_family !== null
                ? Typography::present($s->font_family ?? $org['typography']['font_family'], $s->heading_font_family ?? ($s->font_family !== null ? null : $org['typography']['heading_font_family']))
                : $org['typography'],
            'welcome' => [
                'title' => ($s?->welcome_title ?? []) !== [] ? (object) $s->welcome_title : $org['welcome']['title'],
                'text' => ($s?->welcome_text ?? []) !== [] ? (object) $s->welcome_text : $org['welcome']['text'],
                'image_url' => $s?->welcomeImageUrl() ?? $org['welcome']['image_url'],
            ],
            'app_icon_url' => $org['app_icon_url'],
        ];
    }

    /** @param array<string, mixed>|null $c @return array<string, mixed> */
    public static function contact(?array $c): array
    {
        $c ??= [];

        return [
            'email' => $c['email'] ?? null,
            'phone' => $c['phone'] ?? null,
            'emergency_phone' => $c['emergency_phone'] ?? null,
            'website' => $c['website'] ?? null,
            'address' => $c['address'] ?? null,
            'hours' => $c['hours'] ?? null,
            'socials' => (object) ($c['socials'] ?? []),
        ];
    }

    /** @return array<string, mixed> */
    public static function stage(Stage $s): array
    {
        return ['id' => $s->uuid, 'name' => $s->name, 'description' => $s->description, 'color' => $s->color, 'sort_order' => $s->sort_order];
    }

    /** @return array<string, mixed> */
    public static function artist(Artist $a): array
    {
        return [
            'id' => $a->uuid,
            'name' => $a->name,
            'bio' => $a->bio,
            'genre' => $a->genre,
            'country' => $a->country,
            'image_url' => $a->imageUrl(),
            'links' => (object) ($a->links ?? []),
            'published' => $a->published,
        ];
    }

    /** @return array<string, mixed> */
    public static function performance(Performance $p, string $artistUuid, string $stageUuid): array
    {
        return [
            'id' => $p->uuid,
            'artist' => $artistUuid,
            'stage' => $stageUuid,
            'starts_at' => $p->starts_at->toIso8601ZuluString(),
            'ends_at' => $p->ends_at->toIso8601ZuluString(),
            'title' => $p->title,
            'description' => $p->description,
            'status' => $p->status,
            'changed_at' => $p->changed_at?->toIso8601ZuluString(),
        ];
    }

    /** @return array<string, mixed> */
    public static function faq(FaqItem $f): array
    {
        return ['id' => $f->uuid, 'category' => $f->category, 'question' => $f->question, 'answer' => $f->answer, 'sort_order' => $f->sort_order, 'published' => $f->published];
    }

    /** @return array<string, mixed> */
    public static function info(InfoPage $i): array
    {
        return ['id' => $i->uuid, 'category' => $i->category, 'title' => $i->title, 'body' => $i->body, 'sort_order' => $i->sort_order, 'published' => $i->published];
    }

    /** @return array<string, mixed> */
    public static function news(NewsPost $n, ?PushNotification $push = null): array
    {
        return array_filter([
            'id' => $n->uuid,
            'title' => $n->title,
            'body' => $n->body,
            'pinned' => $n->pinned,
            'published_at' => $n->published_at?->toIso8601ZuluString(),
            'status' => $n->published_at === null ? 'draft' : ($n->isPublished() ? 'published' : 'scheduled'),
            'push' => $push !== null ? self::push($push) : null,
        ], fn ($v) => $v !== null) + ['published_at' => null];
    }

    /** @return array<string, mixed> */
    public static function push(PushNotification $p): array
    {
        return [
            'id' => $p->uuid,
            'kind' => $p->kind,
            'title' => $p->title,
            'body' => $p->body,
            'audience' => $p->audience,
            'performance' => $p->performance_uuid,
            'status' => $p->status,
            'recipients' => $p->recipients,
            'delivered' => $p->delivered,
            'failed' => $p->failed,
            'sent_at' => $p->sent_at?->toIso8601ZuluString(),
            'created_at' => $p->created_at?->toIso8601ZuluString(),
        ];
    }

    /** @return array{id: string, name: string, starts_at: string, ends_at: string, timezone: string} */
    public static function event(Event $e): array
    {
        return ['id' => $e->uuid, 'name' => $e->name, 'starts_at' => $e->starts_at->toIso8601ZuluString(), 'ends_at' => $e->ends_at->toIso8601ZuluString(), 'timezone' => $e->timezone];
    }
}
