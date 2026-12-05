<?php

namespace Tests\Concerns;

use EventOS\Modules\Identity\Database\Factories\VisitorFactory;
use EventOS\Modules\Identity\Models\Visitor;
use Illuminate\Testing\TestResponse;

/** Visitor requests use real access tokens (as the app does), not Sanctum::actingAs(). */
trait InteractsWithVisitors
{
    /** @return array{visitor: Visitor, auth: array<string, mixed>} */
    protected function visitorSession(?Visitor $visitor = null, string $deviceName = 'Testtoestel'): array
    {
        $visitor ??= Visitor::factory()->create();

        $response = $this->postJson(self::API.'/visitor/auth/login', [
            'email' => $visitor->email,
            'password' => VisitorFactory::PASSWORD,
            'device' => ['name' => $deviceName, 'platform' => 'android', 'app_version' => '1.0.0'],
        ])->assertOk();

        return ['visitor' => $visitor, 'auth' => $response->json('auth')];
    }

    /** @param array<string, mixed> $data */
    protected function asVisitor(string $accessToken, string $method, string $uri, array $data = [], array $headers = []): TestResponse
    {
        // Guards cache the resolved user per application instance; reset between requests.
        $this->app['auth']->forgetGuards();
        $this->app->forgetScopedInstances(); // TenantContext is per request

        return $this->json($method, $uri, $data, ['Authorization' => 'Bearer '.$accessToken] + $headers);
    }
}
