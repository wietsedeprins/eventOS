<?php

declare(strict_types=1);

namespace EventOS\Modules\Experience\Push;

use Illuminate\Support\Facades\Log;

/** Development driver: logs what would be sent (without the token) and reports delivery. */
final class LogPushGateway implements PushGateway
{
    public function send(array $messages): array
    {
        foreach ($messages as $m) {
            Log::info('push', ['platform' => $m->platform, 'title' => $m->title, 'body' => $m->body, 'data' => $m->data]);
        }

        return array_map(fn () => PushResult::delivered(), $messages);
    }
}
