<?php

declare(strict_types=1);

namespace EventOS\Modules\Experience\Actions;

use EventOS\Modules\Audit\AuditLogger;
use EventOS\Modules\Events\Models\Event;
use EventOS\Modules\Experience\Models\PushNotification;
use EventOS\Modules\Experience\Push\SendPushNotification;
use EventOS\Modules\Identity\Models\User;
use EventOS\Shared\Exceptions\DomainRuleViolation;
use EventOS\Shared\Saas\Entitlements;

/**
 * Creates a push notification and queues it for delivery. Limited per event per hour so a
 * mistake cannot flood visitors' phones. Needs the push module in the customer's plan. Audited.
 */
final class QueuePushNotification
{
    public function __construct(
        private readonly AuditLogger $audit,
        private readonly Entitlements $entitlements,
    ) {}

    /**
     * @param  array<string, string>  $title
     * @param  array<string, string>  $body
     * @param  array<string, string>  $data
     */
    public function __invoke(Event $event, string $kind, array $title, array $body, array $data, User $user, ?string $performanceUuid = null): PushNotification
    {
        $this->entitlements->ensureModule($event->organization_id, Entitlements::MODULE_PUSH);

        $max = (int) config('eventos.push.max_per_event_per_hour');
        $recent = PushNotification::query()->where('event_id', $event->id)->where('created_at', '>=', now()->subHour())->count();
        if ($recent >= $max) {
            throw new DomainRuleViolation('push_limit_reached', "Maximaal {$max} pushmeldingen per uur voor dit evenement.", 429);
        }

        $notification = PushNotification::query()->create([
            'event_id' => $event->id,
            'kind' => $kind,
            'title' => $title,
            'body' => $body,
            'data' => $data + ['event' => $event->uuid],
            'audience' => $performanceUuid !== null ? 'favorites' : 'all',
            'performance_uuid' => $performanceUuid,
            'status' => 'queued',
            'created_by_user_id' => $user->id,
        ]);
        $this->audit->record('experience.push_queued', $notification, ['kind' => $kind, 'audience' => $notification->audience], null, $user);
        SendPushNotification::dispatch($notification->id);

        return $notification->refresh(); // a sync queue has already sent it
    }
}
