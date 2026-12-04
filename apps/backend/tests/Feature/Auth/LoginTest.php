<?php

namespace Tests\Feature\Auth;

use EventOS\Modules\Audit\Models\AuditLog;
use EventOS\Modules\Identity\Database\Factories\UserFactory;
use EventOS\Modules\Identity\Models\User;
use Laravel\Sanctum\PersonalAccessToken;
use Tests\TestCase;

class LoginTest extends TestCase
{
    public function test_login_with_valid_credentials_returns_an_expiring_token(): void
    {
        $user = User::factory()->create(['email' => 'anna@example.com']);

        $response = $this->postJson(self::API.'/auth/login', [
            'email' => 'ANNA@example.com',
            'password' => UserFactory::PASSWORD,
            'device_name' => 'Organizer Portal',
        ])->assertOk();

        $response->assertJsonPath('data.id', $user->uuid)->assertJsonPath('auth.token_type', 'Bearer');

        $token = PersonalAccessToken::findToken($response->json('auth.token'));
        $this->assertNotNull($token);
        $this->assertSame('Organizer Portal', $token->name);
        $this->assertTrue($token->expires_at->between(now()->addMinutes(719), now()->addMinutes(721)));
        $this->assertNotNull($user->fresh()->last_login_at);
        $this->assertDatabaseHas(AuditLog::class, ['action' => 'auth.login', 'actor_user_id' => $user->id]);
    }

    public function test_wrong_password_and_unknown_email_get_the_same_answer(): void
    {
        $user = User::factory()->create(['email' => 'anna@example.com']);

        $wrong = $this->postJson(self::API.'/auth/login', ['email' => 'anna@example.com', 'password' => 'fout-wachtwoord']);
        $unknown = $this->postJson(self::API.'/auth/login', ['email' => 'niemand@example.com', 'password' => 'fout-wachtwoord']);

        $wrong->assertUnauthorized()->assertJsonPath('code', 'invalid_credentials');
        $unknown->assertUnauthorized()->assertJsonPath('code', 'invalid_credentials');
        $this->assertSame($wrong->json('title'), $unknown->json('title'));

        $this->assertDatabaseHas(AuditLog::class, ['action' => 'auth.login_failed', 'actor_user_id' => $user->id]);
        $this->assertSame(0, PersonalAccessToken::query()->count());
    }

    public function test_disabled_users_cannot_log_in(): void
    {
        User::factory()->disabled()->create(['email' => 'weg@example.com']);

        $this->postJson(self::API.'/auth/login', ['email' => 'weg@example.com', 'password' => UserFactory::PASSWORD])
            ->assertForbidden()->assertJsonPath('code', 'account_disabled');
    }

    public function test_disabled_users_cannot_use_existing_tokens(): void
    {
        $user = User::factory()->create();
        $token = $user->createToken('t')->plainTextToken;
        $user->forceFill(['status' => 'disabled'])->save();

        $this->withToken($token)->getJson(self::API.'/me')
            ->assertForbidden()->assertJsonPath('code', 'account_disabled');
    }

    public function test_login_is_rate_limited(): void
    {
        User::factory()->create(['email' => 'anna@example.com']);

        for ($i = 0; $i < 5; $i++) {
            $this->postJson(self::API.'/auth/login', ['email' => 'anna@example.com', 'password' => 'fout'])->assertUnauthorized();
        }

        $this->postJson(self::API.'/auth/login', ['email' => 'anna@example.com', 'password' => UserFactory::PASSWORD])
            ->assertStatus(429)->assertJsonPath('code', 'too_many_requests')->assertHeader('Retry-After');
    }

    public function test_logout_revokes_only_the_current_token(): void
    {
        $user = User::factory()->create();
        $current = $user->createToken('current')->plainTextToken;
        $other = $user->createToken('other')->plainTextToken;

        $this->withToken($current)->postJson(self::API.'/auth/logout')->assertNoContent();

        $this->app['auth']->forgetGuards();
        $this->withToken($current)->getJson(self::API.'/me')->assertUnauthorized();
        $this->app['auth']->forgetGuards();
        $this->withToken($other)->getJson(self::API.'/me')->assertOk();
        $this->assertDatabaseHas(AuditLog::class, ['action' => 'auth.logout', 'actor_user_id' => $user->id]);
    }

    public function test_logout_all_revokes_every_token(): void
    {
        $user = User::factory()->create();
        $current = $user->createToken('a')->plainTextToken;
        $user->createToken('b');

        $this->withToken($current)->postJson(self::API.'/auth/logout-all')->assertNoContent();

        $this->assertSame(0, $user->tokens()->count());
    }

    public function test_expired_tokens_are_rejected(): void
    {
        $user = User::factory()->create();
        $token = $user->createToken('t', ['*'], now()->subMinute())->plainTextToken;

        $this->withToken($token)->getJson(self::API.'/me')->assertUnauthorized();
    }

    public function test_profile_can_be_read_and_updated(): void
    {
        $user = User::factory()->create(['name' => 'Oud']);

        $this->actingAsUser($user)->patchJson(self::API.'/me', ['name' => 'Nieuw', 'locale' => 'fr', 'email' => 'x@y.z', 'is_platform_admin' => true])
            ->assertOk()->assertJsonPath('data.name', 'Nieuw')->assertJsonPath('data.locale', 'fr');

        $fresh = $user->fresh();
        $this->assertSame($user->email, $fresh->email);
        $this->assertFalse($fresh->is_platform_admin);
    }
}
