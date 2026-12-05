<?php

declare(strict_types=1);

namespace EventOS\Shared\Http;

use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

/** The client-chosen Idempotency-Key header that every money-moving request must carry. */
final class IdempotencyKey
{
    public static function from(Request $request): string
    {
        $key = (string) $request->header('Idempotency-Key');
        if (preg_match('/^[A-Za-z0-9_\-]{16,64}$/', $key) !== 1) {
            throw ValidationException::withMessages(['idempotency_key' => 'De header Idempotency-Key (16–64 tekens) is verplicht.']);
        }

        return $key;
    }
}
