<?php

declare(strict_types=1);

namespace EventOS\Shared\Exceptions;

use RuntimeException;

/**
 * A business rule was violated (e.g. invalid status transition, removing the last admin).
 * Rendered as application/problem+json with a stable machine-readable code.
 */
class DomainRuleViolation extends RuntimeException
{
    public function __construct(
        public readonly string $errorCode,
        string $message,
        public readonly int $status = 409,
        /** @var array<string, mixed> Extra machine-readable members for the problem document. */
        public readonly array $context = [],
    ) {
        parent::__construct($message);
    }
}
