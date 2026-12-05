<?php

declare(strict_types=1);

namespace EventOS\Modules\Experience\Push;

use Illuminate\Http\Client\Pool;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use RuntimeException;

/**
 * Firebase Cloud Messaging HTTP v1. Authenticates with a service account (OAuth 2.0 JWT bearer
 * grant, RS256), caches the access token, and sends one request per message (in parallel,
 * 50 at a time). UNREGISTERED / INVALID_ARGUMENT on the token mark it invalid.
 */
final class FcmPushGateway implements PushGateway
{
    private const SCOPE = 'https://www.googleapis.com/auth/firebase.messaging';

    public function __construct(private readonly string $projectId, private readonly string $credentialsPath) {}

    public function send(array $messages): array
    {
        $token = $this->accessToken();
        $url = "https://fcm.googleapis.com/v1/projects/{$this->projectId}/messages:send";
        $results = [];
        foreach (array_chunk($messages, 50, true) as $chunk) {
            $responses = Http::pool(fn (Pool $pool) => array_map(
                fn (PushMessage $m) => $pool->withToken($token)->timeout(10)->post($url, ['message' => self::payload($m)]),
                $chunk,
            ));
            foreach (array_values($responses) as $response) {
                $results[] = self::result($response);
            }
        }

        return $results;
    }

    /** @return array<string, mixed> */
    public static function payload(PushMessage $m): array
    {
        return [
            'token' => $m->token,
            'notification' => ['title' => $m->title, 'body' => $m->body],
            'data' => $m->data,
            'android' => ['priority' => 'high', 'notification' => ['channel_id' => 'eventos_updates']],
            'apns' => ['payload' => ['aps' => ['sound' => 'default']]],
        ];
    }

    private static function result(mixed $response): PushResult
    {
        if (! $response instanceof Response) {
            return PushResult::failed($response instanceof \Throwable ? $response->getMessage() : 'no response');
        }
        if ($response->successful()) {
            return PushResult::delivered();
        }
        $status = (string) ($response->json('error.status') ?? '');
        $code = (string) collect((array) $response->json('error.details'))->pluck('errorCode')->filter()->first();
        if ($code === 'UNREGISTERED' || $response->status() === 404 || ($status === 'INVALID_ARGUMENT' && $code === 'INVALID_ARGUMENT')) {
            return PushResult::invalidToken($code !== '' ? $code : $status);
        }

        return PushResult::failed($code !== '' ? $code : ($status !== '' ? $status : 'HTTP '.$response->status()));
    }

    private function accessToken(): string
    {
        return Cache::remember('eventos:fcm:token:'.$this->projectId, 3000, function (): string {
            $json = is_readable($this->credentialsPath) ? json_decode((string) file_get_contents($this->credentialsPath), true) : null;
            if (! is_array($json) || ! isset($json['client_email'], $json['private_key'])) {
                throw new RuntimeException('FCM service account credentials are missing or unreadable.');
            }
            $now = time();
            $segments = [
                self::b64(json_encode(['alg' => 'RS256', 'typ' => 'JWT'], JSON_THROW_ON_ERROR)),
                self::b64(json_encode(['iss' => $json['client_email'], 'scope' => self::SCOPE, 'aud' => 'https://oauth2.googleapis.com/token', 'iat' => $now, 'exp' => $now + 3600], JSON_THROW_ON_ERROR)),
            ];
            openssl_sign(implode('.', $segments), $signature, $json['private_key'], OPENSSL_ALGO_SHA256);
            $jwt = implode('.', $segments).'.'.self::b64($signature);
            $response = Http::asForm()->timeout(10)->post('https://oauth2.googleapis.com/token', [
                'grant_type' => 'urn:ietf:params:oauth:grant-type:jwt-bearer',
                'assertion' => $jwt,
            ])->throw();

            return (string) $response->json('access_token');
        });
    }

    private static function b64(string $raw): string
    {
        return rtrim(strtr(base64_encode($raw), '+/', '-_'), '=');
    }
}
