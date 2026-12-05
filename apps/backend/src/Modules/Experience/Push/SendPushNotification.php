<?php

declare(strict_types=1);

namespace EventOS\Modules\Experience\Push;

use EventOS\Modules\Experience\Models\PushNotification;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;

/** Queued after the transaction that created the notification commits. */
final class SendPushNotification implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 3;

    /** A large audience is sent in batches; the worker's --timeout and the queue's retry_after must be larger (docs/OPERATIONS.md §1). */
    public int $timeout = 300;

    /** @var list<int> seconds between attempts */
    public array $backoff = [30, 120];

    public function __construct(public readonly int $notificationId)
    {
        $this->afterCommit();
    }

    public function handle(PushSender $sender): void
    {
        $notification = PushNotification::acrossTenants()->find($this->notificationId);
        if ($notification !== null && $notification->status === 'queued') {
            $sender->send($notification);
        }
    }
}
