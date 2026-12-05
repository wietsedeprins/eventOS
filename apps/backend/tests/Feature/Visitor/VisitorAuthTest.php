<?php

namespace Tests\Feature\Visitor;

use EventOS\Modules\Audit\Models\AuditLog;
use EventOS\Modules\Identity\Database\Factories\VisitorFactory;
use EventOS\Modules\Identity\Models\User;
use EventOS\Modules\Identity\Models\Visitor;
use EventOS\Modules\Identity\Models\VisitorDevice;
use EventOS\Modules\Identity\Models\VisitorRefreshToken;
use EventOS\Modules\Identity\Notifications\VisitorResetPasswordNotification;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Password;
use Laravel\Sanctum\PersonalAccessToken;
use Tests\Concerns\InteractsWithVisitors;
use Tests\TestCase;

class VisitorAuthTest extends TestCase
{
    use InteractsWithVisitors;

    private const DEVICE = ['name' => 'iPhone van Noor', 'platform' => 'ios', 'app_version' => '1.0.0'];

    public function test_a_visitor_can_register_and_receives_tokens_for_the_device(): void
    {
        $response = $this->postJson(self::API.'/visitor/auth/register', [
            'name' => 'Noor Vermeulen',
            'email' => 'Noor@Example.com',
            'password' => 'een-sterk-wachtwoord',
            'password_confirmation' => 'een-sterk-wachtwoord',
            'locale' => 'nl',
            'accept_terms' => true,
            'device' => self::DEVICE,
        ]);

        $response->assertCreated()
            ->assertJsonPath('data.email', 'noor@example.com')
            ->assertJsonPath('auth.token_type', 'Bearer')
            ->assertJsonStructure(['auth' => ['access_token', 'access_token_expires_at', 'refresh_token', 'refresh_token_expires_at', 'device_id']])
            ->assertJsonMissingPath('data.password');

        $visitor = Visitor::query()->where('email', 'noor@example.com')->sole();
        $this->assertTrue(Hash::check('een-sterk-wachtwoord', $visitor->password));
        $this->assertSame(64, strlen($response->json('auth.refresh_token')));
        // Only a hash of the refresh token is stored.
        $this->assertDatabaseMissing('visitor_refresh_tokens', ['token_hash' => $response->json('auth.refresh_token')]);
        $this->assertDatabaseHas('visitor_refresh_tokens', ['token_hash' => VisitorRefreshToken::hash($response->json('auth.refresh_token'))]);
        $this->assertDatabaseHas('visitor_devices', ['uuid' => $response->json('auth.device_id'), 'platform' => 'ios']);
        $this->assertDatabaseHas(AuditLog::class, ['action' => 'visitor.registered', 'actor_type' => 'visitor', 'organization_id' => null]);
    }

    public function test_registration_validates_input_and_requires_accepting_the_terms(): void
    {
        Visitor::factory()->create(['email' => 'bestaat@example.com']);

        $this->postJson(self::API.'/visitor/auth/register', [
            'name' => 'X',
            'email' => 'bestaat@example.com',
            'password' => 'kort',
            'password_confirmation' => 'anders',
            'device' => ['name' => 'Toestel', 'platform' => 'windows-phone'],
        ])->assertUnprocessable()->assertJsonValidationErrors(['name', 'email', 'password', 'accept_terms', 'device.platform']);
    }

    public function test_a_visitor_can_log_in_and_use_the_access_token(): void
    {
        $visitor = Visitor::factory()->create(['email' => 'noor@example.com']);

        $auth = $this->postJson(self::API.'/visitor/auth/login', [
            'email' => 'NOOR@example.com', 'password' => VisitorFactory::PASSWORD, 'device' => self::DEVICE,
        ])->assertOk()->assertJsonPath('data.id', $visitor->uuid)->json('auth');

        $this->asVisitor($auth['access_token'], 'GET', self::API.'/visitor/me')
            ->assertOk()->assertJsonPath('data.email', 'noor@example.com');

        $token = PersonalAccessToken::findToken($auth['access_token']);
        $this->assertTrue($token->can('visitor'));
        $this->assertNotNull($token->expires_at);
        $this->assertTrue($token->expires_at->lte(now()->addMinutes(15)));
        $this->assertDatabaseHas(AuditLog::class, ['action' => 'visitor.login', 'actor_type' => 'visitor']);
    }

    public function test_wrong_credentials_and_unknown_accounts_get_the_same_answer(): void
    {
        Visitor::factory()->create(['email' => 'noor@example.com']);

        $wrong = $this->postJson(self::API.'/visitor/auth/login', ['email' => 'noor@example.com', 'password' => 'fout-wachtwoord', 'device' => self::DEVICE]);
        $unknown = $this->postJson(self::API.'/visitor/auth/login', ['email' => 'niemand@example.com', 'password' => 'fout-wachtwoord', 'device' => self::DEVICE]);

        $wrong->assertUnauthorized()->assertJsonPath('code', 'invalid_credentials');
        $unknown->assertUnauthorized()->assertJsonPath('code', 'invalid_credentials');
        $this->assertSame(0, VisitorDevice::query()->count());
        $this->assertDatabaseHas(AuditLog::class, ['action' => 'visitor.login_failed']);
    }

    public function test_a_disabled_visitor_cannot_log_in_or_use_existing_tokens(): void
    {
        $visitor = Visitor::factory()->create();
        $auth = $this->visitorSession($visitor)['auth'];

        $visitor->forceFill(['status' => 'disabled'])->save();

        $this->postJson(self::API.'/visitor/auth/login', ['email' => $visitor->email, 'password' => VisitorFactory::PASSWORD, 'device' => self::DEVICE])
            ->assertForbidden()->assertJsonPath('code', 'account_disabled');
        $this->asVisitor($auth['access_token'], 'GET', self::API.'/visitor/me')->assertForbidden();
    }

    public function test_login_is_rate_limited(): void
    {
        Visitor::factory()->create(['email' => 'noor@example.com']);

        foreach (range(1, 5) as $_) {
            $this->postJson(self::API.'/visitor/auth/login', ['email' => 'noor@example.com', 'password' => 'fout', 'device' => self::DEVICE])->assertUnauthorized();
        }

        $this->postJson(self::API.'/visitor/auth/login', ['email' => 'noor@example.com', 'password' => VisitorFactory::PASSWORD, 'device' => self::DEVICE])
            ->assertStatus(429);
    }

    public function test_the_refresh_token_rotates_and_the_old_access_token_stops_working(): void
    {
        $auth = $this->visitorSession()['auth'];

        $new = $this->postJson(self::API.'/visitor/auth/refresh', ['refresh_token' => $auth['refresh_token']])
            ->assertOk()->json('auth');

        $this->assertNotSame($auth['refresh_token'], $new['refresh_token']);
        $this->assertNotSame($auth['access_token'], $new['access_token']);
        $this->assertSame($auth['device_id'], $new['device_id']);

        $this->asVisitor($auth['access_token'], 'GET', self::API.'/visitor/me')->assertUnauthorized();
        $this->asVisitor($new['access_token'], 'GET', self::API.'/visitor/me')->assertOk();
    }

    public function test_reusing_a_rotated_refresh_token_revokes_the_whole_device(): void
    {
        $auth = $this->visitorSession()['auth'];
        $new = $this->postJson(self::API.'/visitor/auth/refresh', ['refresh_token' => $auth['refresh_token']])->json('auth');

        // An attacker replays the stolen, already used refresh token.
        $this->postJson(self::API.'/visitor/auth/refresh', ['refresh_token' => $auth['refresh_token']])
            ->assertUnauthorized()->assertJsonPath('code', 'refresh_token_reused');

        // The legitimate (newest) tokens of that device are revoked as well.
        $this->postJson(self::API.'/visitor/auth/refresh', ['refresh_token' => $new['refresh_token']])->assertUnauthorized();
        $this->asVisitor($new['access_token'], 'GET', self::API.'/visitor/me')->assertUnauthorized();
        $this->assertNotNull(VisitorDevice::query()->where('uuid', $auth['device_id'])->value('revoked_at'));
    }

    public function test_expired_or_unknown_refresh_tokens_are_refused(): void
    {
        $auth = $this->visitorSession()['auth'];

        $this->postJson(self::API.'/visitor/auth/refresh', ['refresh_token' => str_repeat('a', 64)])
            ->assertUnauthorized()->assertJsonPath('code', 'invalid_refresh_token');

        $this->travel(61)->days();
        $this->postJson(self::API.'/visitor/auth/refresh', ['refresh_token' => $auth['refresh_token']])
            ->assertUnauthorized()->assertJsonPath('code', 'invalid_refresh_token');
    }

    public function test_the_access_token_expires_after_15_minutes(): void
    {
        $auth = $this->visitorSession()['auth'];

        $this->travel(16)->minutes();

        $this->asVisitor($auth['access_token'], 'GET', self::API.'/visitor/me')->assertUnauthorized();
    }

    public function test_logout_revokes_only_the_current_device(): void
    {
        $visitor = Visitor::factory()->create();
        $phone = $this->visitorSession($visitor, 'Telefoon')['auth'];
        $tablet = $this->visitorSession($visitor, 'Tablet')['auth'];

        $this->asVisitor($phone['access_token'], 'POST', self::API.'/visitor/auth/logout')->assertNoContent();

        $this->asVisitor($phone['access_token'], 'GET', self::API.'/visitor/me')->assertUnauthorized();
        $this->postJson(self::API.'/visitor/auth/refresh', ['refresh_token' => $phone['refresh_token']])->assertUnauthorized();
        $this->asVisitor($tablet['access_token'], 'GET', self::API.'/visitor/me')->assertOk();
    }

    public function test_password_reset_mail_contains_an_app_link_and_does_not_reveal_accounts(): void
    {
        Notification::fake();
        $visitor = Visitor::factory()->create(['email' => 'noor@example.com']);

        $known = $this->postJson(self::API.'/visitor/auth/forgot-password', ['email' => 'noor@example.com'])->assertStatus(202);
        $unknown = $this->postJson(self::API.'/visitor/auth/forgot-password', ['email' => 'niemand@example.com'])->assertStatus(202);
        $this->assertSame($known->json(), $unknown->json());

        Notification::assertSentTo($visitor, VisitorResetPasswordNotification::class, function (VisitorResetPasswordNotification $n) use ($visitor) {
            $mail = $n->toMail($visitor);

            return str_starts_with($mail->actionUrl, 'eventos://app/reset-password?token=') && str_contains($mail->actionUrl, 'noor%40example.com');
        });
        Notification::assertSentTimes(VisitorResetPasswordNotification::class, 1);
    }

    public function test_a_password_reset_signs_out_every_device(): void
    {
        $visitor = Visitor::factory()->create(['email' => 'noor@example.com']);
        $auth = $this->visitorSession($visitor)['auth'];
        $token = Password::broker('visitors')->createToken($visitor);

        $this->postJson(self::API.'/visitor/auth/reset-password', [
            'email' => 'noor@example.com', 'token' => $token,
            'password' => 'nieuw-sterk-wachtwoord', 'password_confirmation' => 'nieuw-sterk-wachtwoord',
        ])->assertOk();

        $this->assertTrue(Hash::check('nieuw-sterk-wachtwoord', $visitor->fresh()->password));
        $this->asVisitor($auth['access_token'], 'GET', self::API.'/visitor/me')->assertUnauthorized();
        $this->postJson(self::API.'/visitor/auth/refresh', ['refresh_token' => $auth['refresh_token']])->assertUnauthorized();

        $this->postJson(self::API.'/visitor/auth/reset-password', [
            'email' => 'noor@example.com', 'token' => $token,
            'password' => 'nog-een-wachtwoord', 'password_confirmation' => 'nog-een-wachtwoord',
        ])->assertUnprocessable()->assertJsonPath('code', 'invalid_reset_token');
    }

    public function test_reset_tokens_of_users_and_visitors_are_separate(): void
    {
        $visitor = Visitor::factory()->create(['email' => 'zelfde@example.com']);
        $user = User::factory()->create(['email' => 'zelfde@example.com']);
        $userToken = Password::broker()->createToken($user);

        $this->postJson(self::API.'/visitor/auth/reset-password', [
            'email' => 'zelfde@example.com', 'token' => $userToken,
            'password' => 'nieuw-sterk-wachtwoord', 'password_confirmation' => 'nieuw-sterk-wachtwoord',
        ])->assertUnprocessable();

        $this->assertTrue(Hash::check(VisitorFactory::PASSWORD, $visitor->fresh()->password));
    }

    public function test_profile_can_be_viewed_and_updated_but_not_the_email(): void
    {
        $session = $this->visitorSession();

        $this->asVisitor($session['auth']['access_token'], 'PATCH', self::API.'/visitor/me', ['name' => 'Noor V.', 'locale' => 'en', 'email' => 'ander@example.com'])
            ->assertOk()->assertJsonPath('data.name', 'Noor V.')->assertJsonPath('data.locale', 'en')
            ->assertJsonPath('data.email', $session['visitor']->email);

        $this->asVisitor($session['auth']['access_token'], 'PATCH', self::API.'/visitor/me', ['locale' => 'xx'])
            ->assertUnprocessable()->assertJsonValidationErrors('locale');
    }

    public function test_changing_the_password_signs_out_other_devices_only(): void
    {
        $visitor = Visitor::factory()->create();
        $phone = $this->visitorSession($visitor, 'Telefoon')['auth'];
        $tablet = $this->visitorSession($visitor, 'Tablet')['auth'];

        $this->asVisitor($phone['access_token'], 'PUT', self::API.'/visitor/me/password', [
            'current_password' => 'fout', 'password' => 'nieuw-sterk-wachtwoord', 'password_confirmation' => 'nieuw-sterk-wachtwoord',
        ])->assertUnprocessable()->assertJsonValidationErrors('current_password');

        $this->asVisitor($phone['access_token'], 'PUT', self::API.'/visitor/me/password', [
            'current_password' => VisitorFactory::PASSWORD, 'password' => 'nieuw-sterk-wachtwoord', 'password_confirmation' => 'nieuw-sterk-wachtwoord',
        ])->assertOk();

        $this->asVisitor($phone['access_token'], 'GET', self::API.'/visitor/me')->assertOk();
        $this->asVisitor($tablet['access_token'], 'GET', self::API.'/visitor/me')->assertUnauthorized();
    }

    public function test_devices_can_be_listed_and_a_lost_device_signed_out(): void
    {
        $visitor = Visitor::factory()->create();
        $phone = $this->visitorSession($visitor, 'Telefoon')['auth'];
        $lost = $this->visitorSession($visitor, 'Oude telefoon')['auth'];

        $this->asVisitor($phone['access_token'], 'GET', self::API.'/visitor/me/devices')
            ->assertOk()->assertJsonCount(2, 'data')
            ->assertJsonFragment(['id' => $phone['device_id'], 'current' => true])
            ->assertJsonFragment(['id' => $lost['device_id'], 'current' => false]);

        $this->asVisitor($phone['access_token'], 'DELETE', self::API.'/visitor/me/devices/'.$lost['device_id'])->assertNoContent();

        $this->asVisitor($lost['access_token'], 'GET', self::API.'/visitor/me')->assertUnauthorized();
        $this->postJson(self::API.'/visitor/auth/refresh', ['refresh_token' => $lost['refresh_token']])->assertUnauthorized();
    }

    public function test_a_visitor_cannot_sign_out_devices_of_another_visitor(): void
    {
        $mine = $this->visitorSession()['auth'];
        $theirs = $this->visitorSession()['auth'];

        $this->asVisitor($mine['access_token'], 'DELETE', self::API.'/visitor/me/devices/'.$theirs['device_id'])->assertNotFound();
        $this->asVisitor($theirs['access_token'], 'GET', self::API.'/visitor/me')->assertOk();
    }
}
