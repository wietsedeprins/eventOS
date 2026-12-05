<?php

declare(strict_types=1);

namespace EventOS\Shared\Http;

use EventOS\Shared\Exceptions\DomainRuleViolation;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Http\Exceptions\ThrottleRequestsException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Throwable;

/**
 * Renders every API error as RFC 9457 application/problem+json with a stable `code`.
 */
final class ProblemDetails
{
    public static function register(Exceptions $exceptions): void
    {
        $exceptions->render(function (Throwable $e, Request $request): ?JsonResponse {
            if (! $request->is('api/*') && ! $request->expectsJson()) {
                return null;
            }

            return self::fromThrowable($e, $request);
        });
    }

    public static function fromThrowable(Throwable $e, Request $request): JsonResponse
    {
        $headers = [];
        $extra = [];

        [$status, $code, $title, $detail] = match (true) {
            $e instanceof ValidationException => [422, 'validation_failed', 'De invoer is ongeldig.', $e->getMessage()],
            $e instanceof AuthenticationException => [401, 'unauthenticated', 'Niet aangemeld.', null],
            $e instanceof AuthorizationException,
            $e instanceof AccessDeniedHttpException => [403, 'forbidden', 'Geen toegang.', null],
            $e instanceof ModelNotFoundException,
            $e instanceof NotFoundHttpException => [404, 'not_found', 'Niet gevonden.', null],
            $e instanceof ThrottleRequestsException => [429, 'too_many_requests', 'Te veel verzoeken.', null],
            $e instanceof DomainRuleViolation => [$e->status, $e->errorCode, $e->getMessage(), null],
            $e instanceof HttpExceptionInterface => [$e->getStatusCode(), 'http_'.$e->getStatusCode(), $e->getMessage() !== '' ? $e->getMessage() : 'Fout.', null],
            default => [500, 'internal_error', 'Er ging iets mis.', config('app.debug') ? $e->getMessage() : null],
        };

        if ($e instanceof ValidationException) {
            $extra['errors'] = $e->errors();
        }

        if ($e instanceof DomainRuleViolation) {
            $extra += $e->context;
        }

        if ($e instanceof HttpExceptionInterface) {
            $headers = $e->getHeaders();
        }

        $body = array_filter([
            'type' => 'https://docs.eventos.example/errors/'.str_replace('_', '-', $code),
            'title' => $title,
            'status' => $status,
            'code' => $code,
            'detail' => $detail,
            'request_id' => $request->attributes->get('request_id'),
        ], fn ($v) => $v !== null) + $extra;

        return new JsonResponse($body, $status, $headers + ['Content-Type' => 'application/problem+json']);
    }
}
