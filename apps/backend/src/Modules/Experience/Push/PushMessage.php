<?php

declare(strict_types=1);

namespace EventOS\Modules\Experience\Push;

/** One notification for one app installation, already in its language. */
final class PushMessage
{
    /** @param array<string, string> $data */
    public function __construct(
        public readonly string $token,
        public readonly string $platform,
        public readonly string $title,
        public readonly string $body,
        public readonly array $data,
    ) {}
}
