<?php

declare(strict_types=1);

namespace EventOS\Modules\Experience\Http\Controllers;

use EventOS\Modules\Audit\AuditLogger;
use EventOS\Modules\Events\Models\Event;
use EventOS\Modules\Experience\Actions\QueuePushNotification;
use EventOS\Modules\Experience\Models\EventExperience;
use EventOS\Modules\Experience\Models\NewsPost;
use EventOS\Modules\Experience\Models\PushNotification;
use EventOS\Modules\Experience\Models\PushSubscription;
use EventOS\Modules\Experience\Support\Presenter;
use EventOS\Modules\Experience\Support\Translations;
use EventOS\Modules\Tenancy\Models\Organization;
use EventOS\Shared\Exceptions\DomainRuleViolation;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

/** News posts (with optional push on publish) and stand-alone push announcements. */
final class NewsController extends ExperienceController
{
    public function __construct(AuditLogger $audit, private readonly QueuePushNotification $queue)
    {
        parent::__construct($audit);
    }

    public function index(Organization $organization, Event $event): JsonResponse
    {
        Gate::authorize('view', $event);
        $posts = NewsPost::query()->where('event_id', $event->id)
            ->orderByRaw('published_at IS NULL DESC')->orderByDesc('published_at')->orderByDesc('id')->limit(200)->get();
        $pushes = PushNotification::query()->whereIn('id', $posts->pluck('push_notification_id')->filter())->get()->keyBy('id');

        return response()->json(['data' => $posts->map(fn (NewsPost $n) => Presenter::news($n, $pushes[$n->push_notification_id] ?? null))->values()]);
    }

    public function store(Request $request, Organization $organization, Event $event): JsonResponse
    {
        Gate::authorize('manageContent', $event);
        $data = $this->validatePost($request, $event, true);
        $post = new NewsPost(['event_id' => $event->id, 'created_by_user_id' => $this->user($request)->id]);

        return response()->json(['data' => $this->save($post, $data, $event, $request, 'experience.news_created')], 201);
    }

    public function update(Request $request, Organization $organization, Event $event, string $news): JsonResponse
    {
        Gate::authorize('manageContent', $event);
        $post = $this->find(NewsPost::class, $event, $news);

        return response()->json(['data' => $this->save($post, $this->validatePost($request, $event, false), $event, $request, 'experience.news_updated')]);
    }

    public function destroy(Request $request, Organization $organization, Event $event, string $news): Response
    {
        Gate::authorize('manageContent', $event);
        $post = $this->find(NewsPost::class, $event, $news);
        DB::transaction(function () use ($post, $event, $request): void {
            $post->delete();
            EventExperience::bump($event);
            $this->audit->record('experience.news_deleted', $post, [], null, $this->user($request));
        });

        return response()->noContent();
    }

    // --- Push announcements -----------------------------------------------------------

    public function pushes(Organization $organization, Event $event): JsonResponse
    {
        Gate::authorize('view', $event);
        $subscriptions = PushSubscription::query()->where('event_id', $event->id);

        return response()->json([
            'data' => PushNotification::query()->where('event_id', $event->id)->orderByDesc('id')->limit(100)->get()
                ->map(fn (PushNotification $p) => Presenter::push($p))->values(),
            'meta' => [
                'subscribers' => (clone $subscriptions)->whereHas('device', fn ($q) => $q->whereNotNull('token')->whereNull('token_invalid_at'))->count(),
                'news_subscribers' => (clone $subscriptions)->where('news', true)->count(),
                'program_subscribers' => (clone $subscriptions)->where('program_changes', true)->count(),
                'limit_per_hour' => (int) config('eventos.push.max_per_event_per_hour'),
                'sent_last_hour' => PushNotification::query()->where('event_id', $event->id)->where('created_at', '>=', now()->subHour())->count(),
            ],
        ]);
    }

    public function sendPush(Request $request, Organization $organization, Event $event): JsonResponse
    {
        Gate::authorize('manageContent', $event);
        $settings = $this->settings($event);
        $data = $request->validate([
            'title' => ['required', ...Translations::rules($settings, true, 65)],
            'body' => ['required', ...Translations::rules($settings, true, 240)],
        ]);
        $push = ($this->queue)($event, 'announcement', Translations::clean($data['title']) ?? [], Translations::clean($data['body']) ?? [], ['type' => 'announcement'], $this->user($request));

        return response()->json(['data' => Presenter::push($push)], 202);
    }

    // --- Helpers ------------------------------------------------------------------------

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function save(NewsPost $post, array $data, Event $event, Request $request, string $action): array
    {
        $publish = $data['publish'] ?? null;          // 'now' | 'draft' | ISO time (scheduled)
        $push = (bool) ($data['push'] ?? false);
        unset($data['publish'], $data['push']);

        if ($publish === 'now') {
            $data['published_at'] = $post->isPublished() ? $post->published_at : now();
        } elseif ($publish === 'draft') {
            $data['published_at'] = null;
        } elseif ($publish !== null) {
            $data['published_at'] = Carbon::parse($publish)->utc();
        }

        $notification = DB::transaction(function () use ($post, $data, $event, $request, $action, $push) {
            $post->fill($data)->save();
            $notification = null;
            if ($push && $post->push_notification_id === null) {
                if (! $post->isPublished()) {
                    throw new DomainRuleViolation('news_not_published', 'Een pushmelding kan pas verstuurd worden wanneer het bericht gepubliceerd is.', 422);
                }
                $notification = ($this->queue)($event, 'news', $this->short($post->title, 65), $this->short($post->body, 240), ['type' => 'news', 'id' => $post->uuid], $this->user($request));
                $post->forceFill(['push_notification_id' => $notification->id])->save();
            }
            EventExperience::bump($event);
            $this->audit->record($action, $post, ['push' => $notification !== null], null, $this->user($request));

            return $notification;
        });

        $notification = $notification?->refresh();
        $notification ??= $post->push_notification_id !== null ? PushNotification::query()->find($post->push_notification_id) : null;

        return Presenter::news($post, $notification);
    }

    /**
     * @param  array<string, string>  $text
     * @return array<string, string>
     */
    private function short(array $text, int $max): array
    {
        return array_map(fn (string $t) => mb_strlen($t) > $max ? rtrim(mb_substr($t, 0, $max - 1)).'…' : $t, $text);
    }

    /** @return array<string, mixed> */
    private function validatePost(Request $request, Event $event, bool $creating): array
    {
        $settings = $this->settings($event);
        $req = $creating ? 'required' : 'sometimes';
        $data = $request->validate([
            'title' => [$req, ...Translations::rules($settings, true, 120)],
            'body' => [$req, ...Translations::rules($settings, true, 5000)],
            'pinned' => ['sometimes', 'boolean'],
            'publish' => ['sometimes', 'string', function (string $attr, mixed $value, \Closure $fail): void {
                if (! in_array($value, ['now', 'draft'], true) && strtotime((string) $value) === false) {
                    $fail('publish: gebruik "now", "draft" of een tijdstip.');
                }
            }],
            'push' => ['sometimes', 'boolean'],
        ]);
        foreach (['title', 'body'] as $f) {
            if (array_key_exists($f, $data)) {
                $data[$f] = Translations::clean($data[$f]);
            }
        }

        return $data;
    }
}
