<?php

namespace Tests\Feature\Auth;

use EventOS\Modules\Audit\Models\AuditLog;
use EventOS\Modules\Identity\Models\User;
use Tests\TestCase;

class RegistrationTest extends TestCase
{
    private function payload(array $overrides = []): array
    {
        return array_merge([
            'name' => 'Jan Peeters',
            'email' => 'Jan.Peeters@Example.com ',
            'password' => 'een-lang-wachtwoord',
            'password_confirmation' => 'een-lang-wachtwoord',
            'device_name' => 'portal',
        ], $overrides);
    }

    public function test_a_user_can_register_and_receives_a_token(): void
    {
        $response = $this->postJson(self::API.'/auth/register', $this->payload())->assertCreated();

        $response->assertJsonPath('data.email', 'jan.peeters@example.com')
            ->assertJsonPath('data.email_verified', false)
            ->assertJsonPath('data.is_platform_admin', false)
            ->assertJsonPath('auth.token_type', 'Bearer')
            ->assertJsonStructure(['data' => ['id', 'name', 'email'], 'auth' => ['token', 'expires_at']])
            ->assertJsonMissingPath('data.password');

        $this->assertMatchesRegularExpression('/^[0-9a-f-]{36}$/', $response->json('data.id'));

        $user = User::query()->where('email', 'jan.peeters@example.com')->sole();
        $this->assertNotSame('een-lang-wachtwoord', $user->password);
        $this->assertDatabaseHas(AuditLog::class, ['action' => 'auth.registered', 'actor_user_id' => $user->id, 'organization_id' => null]);

        $this->withToken($response->json('auth.token'))->getJson(self::API.'/me')
            ->assertOk()->assertJsonPath('data.id', $user->uuid);
    }

    public function test_registration_cannot_grant_platform_admin_or_status(): void
    {
        $this->postJson(self::API.'/auth/register', $this->payload(['is_platform_admin' => true, 'status' => 'active', 'email_verified_at' => now()]))
            ->assertCreated();

        $user = User::query()->sole();
        $this->assertFalse($user->is_platform_admin);
        $this->assertNull($user->email_verified_at);
    }

    public function test_email_must_be_unique_case_insensitive(): void
    {
        User::factory()->create(['email' => 'jan.peeters@example.com']);

        $this->postJson(self::API.'/auth/register', $this->payload())
            ->assertStatus(422)->assertJsonValidationErrors('email');
    }

    public function test_password_rules_are_enforced(): void
    {
        $this->postJson(self::API.'/auth/register', $this->payload(['password' => 'kort', 'password_confirmation' => 'kort']))
            ->assertStatus(422)->assertJsonValidationErrors('password');

        $this->postJson(self::API.'/auth/register', $this->payload(['password_confirmation' => 'iets-anders-lang']))
            ->assertStatus(422)->assertJsonValidationErrors('password');
    }
}
