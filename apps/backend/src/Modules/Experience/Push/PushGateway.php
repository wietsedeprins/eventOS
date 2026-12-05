<?php

declare(strict_types=1);

namespace EventOS\Modules\Experience\Push;

/**
 * Delivers push messages. Implementations: LogPushGateway (development, tests) and
 * FcmPushGateway (Firebase Cloud Messaging HTTP v1, Android and iOS).
 */
interface PushGateway
{
    /**
     * @param  list<PushMessage>  $messages
     * @return list<PushResult> one per message, same order
     */
    public function send(array $messages): array;
}
