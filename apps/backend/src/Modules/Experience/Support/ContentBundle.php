<?php

declare(strict_types=1);

namespace EventOS\Modules\Experience\Support;

use Carbon\CarbonInterface;
use EventOS\Modules\Events\Models\Event;
use EventOS\Modules\Experience\Models\Artist;
use EventOS\Modules\Experience\Models\EventExperience;
use EventOS\Modules\Experience\Models\FaqItem;
use EventOS\Modules\Experience\Models\InfoPage;
use EventOS\Modules\Experience\Models\NewsPost;
use EventOS\Modules\Experience\Models\Performance;
use EventOS\Modules\Experience\Models\Stage;
use EventOS\Modules\Tenancy\Models\Branding;

/**
 * Everything the visitor app shows about an event, in one document it stores offline:
 * program (stages, artists, performances with their festival day), FAQ, practical
 * information, news, contact details, languages and branding. Only published content.
 *
 * The app syncs with If-None-Match: the ETag changes with the content version and when a
 * scheduled news item becomes visible.
 */
final class ContentBundle
{
    public const FORMAT = 1;

    /** Performances that start before this local hour belong to the previous festival day. */
    public const DAY_STARTS_AT_HOUR = 6;

    /** @return array{etag: string, body: array<string, mixed>|null} */
    public static function for(Event $event, ?string $ifNoneMatch = null): array
    {
        $settings = EventExperience::acrossTenants()->where('event_id', $event->id)->first();
        $etag = self::etag($event, $settings);
        if ($ifNoneMatch !== null && trim($ifNoneMatch, ' "W/') === $etag) {
            return ['etag' => $etag, 'body' => null];
        }

        return ['etag' => $etag, 'body' => self::build($event, $settings, $etag)];
    }

    public static function etag(Event $event, ?EventExperience $settings): string
    {
        $news = NewsPost::acrossTenants()->where('event_id', $event->id)->whereNotNull('published_at')->where('published_at', '<=', now())
            ->selectRaw('COUNT(*) AS n, MAX(published_at) AS last')->first();

        // The organization's branding is part of the bundle (fallback for the event's own).
        $branding = Branding::acrossTenants()->where('organization_id', $event->organization_id)->value('updated_at');

        return sha1(implode('|', [self::FORMAT, $event->uuid, $settings->content_version ?? 0, $event->updated_at?->getTimestamp(), $news->n ?? 0, $news->last ?? '', (string) $branding]));
    }

    /** @return array<string, mixed> */
    private static function build(Event $event, ?EventExperience $settings, string $etag): array
    {
        $scope = fn (string $model) => $model::acrossTenants()->where('event_id', $event->id);

        $stages = $scope(Stage::class)->orderBy('sort_order')->orderBy('id')->get();
        $artists = $scope(Artist::class)->where('published', true)->orderBy('name')->get();
        $stageUuids = $stages->pluck('uuid', 'id');
        $artistUuids = $artists->pluck('uuid', 'id');
        $performances = $scope(Performance::class)->whereIn('artist_id', $artists->pluck('id'))->orderBy('starts_at')->orderBy('id')->get();

        return [
            'format' => self::FORMAT,
            'version' => $settings->content_version ?? 0,
            'etag' => $etag,
            'generated_at' => now()->toIso8601ZuluString(),
            'event' => Presenter::event($event) + [
                'name' => $event->name,
                'description' => $event->description,
                'visitor_info' => $event->visitor_info,
                'location' => ['venue' => $event->venue, 'address_line' => $event->address_line, 'postal_code' => $event->postal_code, 'city' => $event->city, 'country' => $event->country, 'latitude' => $event->latitude, 'longitude' => $event->longitude],
            ],
            'default_locale' => $settings->default_locale ?? 'nl',
            'locales' => $settings->locales ?? ['nl'],
            'branding' => Presenter::branding($settings, $event->organization->branding),
            'contact' => Presenter::contact($settings?->contact),
            'stages' => $stages->map(fn (Stage $s) => Presenter::stage($s))->values(),
            'artists' => $artists->map(function (Artist $a) {
                $row = Presenter::artist($a);
                unset($row['published']);

                return $row;
            })->values(),
            'performances' => $performances->filter(fn (Performance $p) => isset($stageUuids[$p->stage_id]))
                ->map(fn (Performance $p) => Presenter::performance($p, $artistUuids[$p->artist_id], $stageUuids[$p->stage_id]) + [
                    'day' => self::day($p->starts_at, $event->timezone),
                    // Wall-clock times in the event's time zone: the app shows these as-is.
                    'starts_local' => $p->starts_at->copy()->setTimezone($event->timezone)->format('Y-m-d\\TH:i'),
                    'ends_local' => $p->ends_at->copy()->setTimezone($event->timezone)->format('Y-m-d\\TH:i'),
                ])->values(),
            'faq' => $scope(FaqItem::class)->where('published', true)->orderBy('sort_order')->orderBy('id')->get()
                ->map(function (FaqItem $f) {
                    $row = Presenter::faq($f);
                    unset($row['published']);

                    return $row;
                })->values(),
            'info' => $scope(InfoPage::class)->where('published', true)->orderBy('sort_order')->orderBy('id')->get()
                ->map(function (InfoPage $i) {
                    $row = Presenter::info($i);
                    unset($row['published']);

                    return $row;
                })->values(),
            'news' => $scope(NewsPost::class)->whereNotNull('published_at')->where('published_at', '<=', now())
                ->orderByDesc('pinned')->orderByDesc('published_at')->limit(100)->get()
                ->map(fn (NewsPost $n) => ['id' => $n->uuid, 'title' => $n->title, 'body' => $n->body, 'pinned' => $n->pinned, 'published_at' => $n->published_at?->toIso8601ZuluString()])->values(),
        ];
    }

    /** Festival day (YYYY-MM-DD, event time zone) of a start time; the night belongs to the day before. */
    public static function day(CarbonInterface $startsAt, string $timezone): string
    {
        return $startsAt->copy()->setTimezone($timezone)->subHours(self::DAY_STARTS_AT_HOUR)->format('Y-m-d');
    }
}
