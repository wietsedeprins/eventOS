<?php

declare(strict_types=1);

namespace EventOS\Modules\Experience\Push;

use EventOS\Modules\Experience\Models\EventExperience;
use EventOS\Modules\Experience\Models\PushDevice;
use EventOS\Modules\Experience\Models\PushNotification;
use EventOS\Modules\Experience\Models\PushSubscription;
use EventOS\Modules\Experience\Support\Translations;

/**
 * Sends one push notification to its audience, each installation in its own language
 * (falling back to the event's default language):
 *
 *  news / announcement → installations following the event with news notifications on;
 *  program_change      → installations with program notifications on that have the
 *                         performance among their favorites.
 *
 * Tokens the provider reports as dead are marked and never used again.
 */
final class PushSender
{
    public function __construct(private readonly PushGateway $gateway) {}

    public function send(PushNotification $notification): PushNotification
    {
        $settings = EventExperience::acrossTenants()->where('event_id', $notification->event_id)->first();
        $default = $settings->default_locale ?? 'nl';

        $subscriptions = PushSubscription::acrossTenants()->with('device')
            ->where('organization_id', $notification->organization_id)->where('event_id', $notification->event_id)
            ->where($notification->kind === 'program_change' ? 'program_changes' : 'news', true)
            ->get()
            ->filter(fn (PushSubscription $s) => $s->device->canReceive())
            ->filter(fn (PushSubscription $s) => $notification->audience !== 'favorites'
                || in_array($notification->performance_uuid, $s->favorites ?? [], true))
            ->values();

        $messages = [];
        $devices = [];
        foreach ($subscriptions as $s) {
            $locale = $s->device->locale;
            $messages[] = new PushMessage(
                (string) $s->device->token,
                $s->device->platform,
                (string) Translations::pick($notification->title, $locale, $default),
                (string) Translations::pick($notification->body, $locale, $default),
                array_map('strval', ($notification->data ?? []) + ['notification' => $notification->uuid, 'kind' => $notification->kind]),
            );
            $devices[] = $s->device;
        }

        $delivered = 0;
        $failed = 0;
        foreach (array_chunk(array_keys($messages), 500) as $keys) {
            $results = $this->gateway->send(array_map(fn ($k) => $messages[$k], $keys));
            foreach ($keys as $i => $k) {
                $result = $results[$i] ?? PushResult::failed('no result');
                if ($result->delivered) {
                    $delivered++;

                    continue;
                }
                $failed++;
                if ($result->tokenInvalid) {
                    /** @var PushDevice $device */
                    $device = $devices[$k];
                    $device->forceFill(['token_invalid_at' => now()])->save();
                }
            }
        }

        $notification->forceFill([
            'status' => count($messages) > 0 && $delivered === 0 ? 'failed' : 'sent',
            'recipients' => count($messages),
            'delivered' => $delivered,
            'failed' => $failed,
            'sent_at' => now(),
        ])->save();

        return $notification;
    }
}
