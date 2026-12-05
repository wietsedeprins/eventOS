<?php

declare(strict_types=1);

namespace EventOS\Modules\Experience\Push;

final class PushResult
{
    private function __construct(
        public readonly bool $delivered,
        /** The provider says this token will never work again (app removed, token rotated). */
        public readonly bool $tokenInvalid,
        public readonly ?string $error,
    ) {}

    public static function delivered(): self
    {
        return new self(true, false, null);
    }

    public static function invalidToken(string $error): self
    {
        return new self(false, true, $error);
    }

    public static function failed(string $error): self
    {
        return new self(false, false, $error);
    }
}
