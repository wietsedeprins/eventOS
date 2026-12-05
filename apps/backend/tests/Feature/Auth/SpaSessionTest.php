<?php

namespace Tests\Feature\Auth;

use EventOS\Modules\Audit\Models\AuditLog;
use EventOS\Modules\Identity\Database\Factories\UserFactory;
use EventOS\Modules\Identity\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Password;
use Laravel\Sanctum\PersonalAccessToken;
use Tests\TestCase;

/** First-party SPAs authenticate with a session cookie (Sanctum stateful), not a token. */
class SpaSessionTest extends TestCase
{
    private const SPA = 'http://localhost:5173';

    protected function setUp(): void
    {
        parent::setUp();
        config(['session.driver' => 'database', 'sanctum.stateful' => ['localhost:5173']]);
    }

    private function spa(): static
    {
        return $this->withHeaders(['Origin' => self::SPA, 'Referer' => self::SPA.'/login']);
    }

    /** Simulates the next browser request: no cached guard state, only the session cookie. */
    private function nextRequest(string $sessionId): static
    {
        $this->freshProcess();

        return $this->spa()->withCredentials()->withCookie(config('session.cookie'), $sessionId);
    }

    /** Each browser request is a new PHP process: drop cached guards and the in-memory session store. */
    private function freshProcess(): void
    {
        $this->defaultHeaders = [];
        $this->defaultCookies = [];
        $this->withCredentials = false;
        $this->app['auth']->forgetGuards();
        $this->app->forgetInstance('auth.driver');
        $this->app['session']->forgetDrivers();
        $this->app->forgetInstance('session.store');
    }

    private function sessionIdFrom($response): string
    {
        $cookie = collect($response->headers->getCookies())->first(fn ($c) => $c->getName() === config('session.cookie'));
        $this->assertNotNull($cookie, 'Session cookie was not set.');

        // EncryptCookies prefixes the value with an HMAC of the cookie name ("hash|value").
        $value = decrypt($cookie->getValue(), false);

        return str_contains($value, '|') ? explode('|', $value, 2)[1] : $value;
    }

    public function test_spa_login_starts_a_session_and_issues_no_token(): void
    {
        $user = User::factory()->create(['email' => 'anna@example.com']);

        $response = $this->spa()->postJson(self::API.'/auth/login', ['email' => 'anna@example.com', 'password' => UserFactory::PASSWORD])
            ->assertOk()
            ->assertJsonPath('auth.token_type', 'session')
            ->assertJsonPath('auth.token', null);

        $this->assertSame(0, PersonalAccessToken::query()->count());
        $this->assertDatabaseHas('sessions', ['user_id' => $user->id]);

        $session = $this->sessionIdFrom($response);
        $this->nextRequest($session)->getJson(self::API.'/me')->assertOk()->assertJsonPath('data.id', $user->uuid);

        $this->nextRequest($session)->postJson(self::API.'/auth/logout')->assertNoContent();
        $this->assertDatabaseMissing('sessions', ['user_id' => $user->id]);
        // The audit entry is attributed to the user, even though the session is already gone.
        $this->assertDatabaseHas(AuditLog::class, ['action' => 'auth.logout', 'actor_type' => 'user', 'actor_user_id' => $user->id]);

        $this->nextRequest($session)->getJson(self::API.'/me')->assertUnauthorized();
    }

    public function test_a_session_cookie_from_another_origin_is_ignored(): void
    {
        $user = User::factory()->create(['email' => 'anna@example.com']);
        $response = $this->spa()->postJson(self::API.'/auth/login', ['email' => 'anna@example.com', 'password' => UserFactory::PASSWORD]);
        $session = $this->sessionIdFrom($response);

        $this->freshProcess();
        $this->withHeaders(['Origin' => 'https://evil.example', 'Referer' => 'https://evil.example/'])
            ->withCredentials()->withCookie(config('session.cookie'), $session)
            ->getJson(self::API.'/me')
            ->assertUnauthorized();
    }

    public function test_non_spa_clients_still_receive_bearer_tokens(): void
    {
        User::factory()->create(['email' => 'anna@example.com']);

        $this->postJson(self::API.'/auth/login', ['email' => 'anna@example.com', 'password' => UserFactory::PASSWORD])
            ->assertOk()->assertJsonPath('auth.token_type', 'Bearer');

        $this->assertSame(0, DB::table('sessions')->count());
    }

    public function test_password_reset_ends_all_sessions(): void
    {
        $user = User::factory()->create(['email' => 'anna@example.com']);
        $session = $this->sessionIdFrom($this->spa()->postJson(self::API.'/auth/login', ['email' => 'anna@example.com', 'password' => UserFactory::PASSWORD]));
        $this->assertDatabaseHas('sessions', ['user_id' => $user->id]);

        $token = Password::broker()->createToken($user);
        $this->freshProcess();
        $this->postJson(self::API.'/auth/reset-password', [
            'email' => 'anna@example.com', 'token' => $token,
            'password' => 'een-heel-nieuw-wachtwoord', 'password_confirmation' => 'een-heel-nieuw-wachtwoord',
        ])->assertOk();

        $this->assertDatabaseMissing('sessions', ['user_id' => $user->id]);
        $this->nextRequest($session)->getJson(self::API.'/me')->assertUnauthorized();
    }

    public function test_changing_the_password_keeps_only_the_current_session(): void
    {
        $user = User::factory()->create(['email' => 'anna@example.com']);
        $login = fn () => $this->sessionIdFrom($this->spa()->postJson(self::API.'/auth/login', ['email' => 'anna@example.com', 'password' => UserFactory::PASSWORD]));
        $other = $login();
        $this->freshProcess();
        $current = $login();
        $user->createToken('phone');

        $this->nextRequest($current)->putJson(self::API.'/me/password', [
            'current_password' => UserFactory::PASSWORD,
            'password' => 'een-heel-nieuw-wachtwoord', 'password_confirmation' => 'een-heel-nieuw-wachtwoord',
        ])->assertNoContent();

        $this->assertSame([$current], DB::table('sessions')->where('user_id', $user->id)->pluck('id')->all());
        $this->assertSame(0, $user->tokens()->count());
        $this->nextRequest($other)->getJson(self::API.'/me')->assertUnauthorized();
        $this->nextRequest($current)->getJson(self::API.'/me')->assertOk();
    }

    public function test_disabling_a_user_ends_their_sessions(): void
    {
        $user = User::factory()->create(['email' => 'anna@example.com']);
        $this->spa()->postJson(self::API.'/auth/login', ['email' => 'anna@example.com', 'password' => UserFactory::PASSWORD]);
        $this->freshProcess();

        $this->actingAsUser(User::factory()->platformAdmin()->create())
            ->postJson(self::API."/admin/users/{$user->uuid}/status", ['status' => 'disabled', 'reason' => 'Misbruik'])
            ->assertOk();

        $this->assertDatabaseMissing('sessions', ['user_id' => $user->id]);
    }
}
