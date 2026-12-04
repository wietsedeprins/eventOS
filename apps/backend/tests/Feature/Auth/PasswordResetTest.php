<?php

namespace Tests\Feature\Auth;

use EventOS\Modules\Audit\Models\AuditLog;
use EventOS\Modules\Identity\Database\Factories\UserFactory;
use EventOS\Modules\Identity\Models\User;
use EventOS\Modules\Identity\Notifications\ResetPasswordNotification;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Password;
use Tests\TestCase;

class PasswordResetTest extends TestCase
{
    public function test_forgot_password_sends_a_reset_link_to_existing_users(): void
    {
        Notification::fake();
        $user = User::factory()->create(['email' => 'anna@example.com']);

        $this->postJson(self::API.'/auth/forgot-password', ['email' => 'Anna@example.com'])->assertStatus(202);

        Notification::assertSentTo($user, ResetPasswordNotification::class, function (ResetPasswordNotification $n) use ($user) {
            $mail = $n->toMail($user);

            return str_contains($mail->actionUrl, 'reset-password?token=') && str_contains($mail->actionUrl, 'anna%40example.com');
        });
        $this->assertDatabaseHas(AuditLog::class, ['action' => 'auth.password_reset_requested', 'actor_user_id' => $user->id]);
    }

    public function test_forgot_password_does_not_reveal_unknown_accounts(): void
    {
        Notification::fake();
        User::factory()->create(['email' => 'anna@example.com']);

        $known = $this->postJson(self::API.'/auth/forgot-password', ['email' => 'anna@example.com']);
        $unknown = $this->postJson(self::API.'/auth/forgot-password', ['email' => 'niemand@example.com']);

        $known->assertStatus(202);
        $unknown->assertStatus(202);
        $this->assertSame($known->json(), $unknown->json());
        Notification::assertSentTimes(ResetPasswordNotification::class, 1);
    }

    public function test_password_can_be_reset_with_a_valid_token_and_all_tokens_are_revoked(): void
    {
        $user = User::factory()->create(['email' => 'anna@example.com']);
        $user->createToken('old-session');
        $token = Password::broker()->createToken($user);

        $this->postJson(self::API.'/auth/reset-password', [
            'email' => 'anna@example.com',
            'token' => $token,
            'password' => 'nieuw-sterk-wachtwoord',
            'password_confirmation' => 'nieuw-sterk-wachtwoord',
        ])->assertOk();

        $this->assertTrue(Hash::check('nieuw-sterk-wachtwoord', $user->fresh()->password));
        $this->assertSame(0, $user->tokens()->count());
        $this->assertDatabaseHas(AuditLog::class, ['action' => 'auth.password_reset', 'actor_user_id' => $user->id]);

        $this->postJson(self::API.'/auth/login', ['email' => 'anna@example.com', 'password' => 'nieuw-sterk-wachtwoord'])->assertOk();
    }

    public function test_reset_token_can_only_be_used_once_and_must_match_the_email(): void
    {
        $anna = User::factory()->create(['email' => 'anna@example.com']);
        User::factory()->create(['email' => 'bob@example.com']);
        $token = Password::broker()->createToken($anna);
        $payload = ['token' => $token, 'password' => 'nieuw-sterk-wachtwoord', 'password_confirmation' => 'nieuw-sterk-wachtwoord'];

        $this->postJson(self::API.'/auth/reset-password', $payload + ['email' => 'bob@example.com'])
            ->assertStatus(422)->assertJsonPath('code', 'invalid_reset_token');

        $this->postJson(self::API.'/auth/reset-password', $payload + ['email' => 'anna@example.com'])->assertOk();
        $this->postJson(self::API.'/auth/reset-password', $payload + ['email' => 'anna@example.com'])
            ->assertStatus(422)->assertJsonPath('code', 'invalid_reset_token');
    }

    public function test_invalid_token_is_rejected(): void
    {
        User::factory()->create(['email' => 'anna@example.com']);

        $this->postJson(self::API.'/auth/reset-password', [
            'email' => 'anna@example.com', 'token' => 'verzonnen', 'password' => 'nieuw-sterk-wachtwoord', 'password_confirmation' => 'nieuw-sterk-wachtwoord',
        ])->assertStatus(422)->assertJsonPath('code', 'invalid_reset_token');
    }

    public function test_change_password_requires_the_current_password_and_revokes_other_tokens(): void
    {
        $user = User::factory()->create();
        $current = $user->createToken('current')->plainTextToken;
        $user->createToken('other');

        $this->withToken($current)->putJson(self::API.'/me/password', [
            'current_password' => 'fout', 'password' => 'nieuw-sterk-wachtwoord', 'password_confirmation' => 'nieuw-sterk-wachtwoord',
        ])->assertStatus(422)->assertJsonValidationErrors('current_password');

        $this->withToken($current)->putJson(self::API.'/me/password', [
            'current_password' => UserFactory::PASSWORD, 'password' => 'nieuw-sterk-wachtwoord', 'password_confirmation' => 'nieuw-sterk-wachtwoord',
        ])->assertNoContent();

        $this->assertSame(1, $user->tokens()->count());
        $this->assertTrue(Hash::check('nieuw-sterk-wachtwoord', $user->fresh()->password));
    }
}
