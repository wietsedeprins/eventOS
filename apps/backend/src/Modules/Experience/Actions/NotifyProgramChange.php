<?php

declare(strict_types=1);

namespace EventOS\Modules\Experience\Actions;

use EventOS\Modules\Events\Models\Event;
use EventOS\Modules\Experience\Models\Artist;
use EventOS\Modules\Experience\Models\EventExperience;
use EventOS\Modules\Experience\Models\Performance;
use EventOS\Modules\Experience\Models\PushNotification;
use EventOS\Modules\Experience\Models\Stage;
use EventOS\Modules\Experience\Support\Translations;
use EventOS\Modules\Identity\Models\User;

/**
 * Tells visitors who marked a performance as favorite that it moved or was cancelled,
 * in every language the event offers.
 */
final class NotifyProgramChange
{
    private const TEXT = [
        'cancelled' => [
            'nl' => 'Geannuleerd: :artist (:stage, :time)',
            'en' => 'Cancelled: :artist (:stage, :time)',
            'fr' => 'Annulé : :artist (:stage, :time)',
            'de' => 'Abgesagt: :artist (:stage, :time)',
        ],
        'changed' => [
            'nl' => 'Gewijzigd: :artist speelt nu :time op :stage',
            'en' => 'Changed: :artist now plays :time on :stage',
            'fr' => 'Modifié : :artist joue désormais :time sur :stage',
            'de' => 'Geändert: :artist spielt jetzt :time auf :stage',
        ],
        'title' => ['nl' => 'Programmawijziging', 'en' => 'Programme change', 'fr' => 'Changement de programme', 'de' => 'Programmänderung'],
    ];

    public function __construct(private readonly QueuePushNotification $queue) {}

    public function __invoke(Event $event, Performance $performance, User $user): PushNotification
    {
        $settings = EventExperience::for($event);
        $artist = Artist::query()->findOrFail($performance->artist_id);
        $stage = Stage::query()->findOrFail($performance->stage_id);
        $kind = $performance->status === Performance::CANCELLED ? 'cancelled' : 'changed';

        $title = [];
        $body = [];
        foreach ($settings->locales as $locale) {
            $time = $performance->starts_at->copy()->setTimezone($event->timezone)->locale($locale)->isoFormat('ddd HH:mm');
            $title[$locale] = $artist->name.' · '.self::TEXT['title'][$locale];
            $body[$locale] = strtr(self::TEXT[$kind][$locale], [
                ':artist' => $artist->name,
                ':stage' => (string) Translations::pick($stage->name, $locale, $settings->default_locale),
                ':time' => $time,
            ]);
        }

        return ($this->queue)($event, 'program_change', $title, $body, ['type' => 'performance', 'id' => $performance->uuid], $user, $performance->uuid);
    }
}
