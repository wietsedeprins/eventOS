<?php

namespace Tests\Feature\Organizations;

use EventOS\Modules\Audit\Models\AuditLog;
use EventOS\Modules\Identity\Authorization\SystemRoles;
use EventOS\Modules\Identity\Models\User;
use EventOS\Modules\Tenancy\Enums\OrganizationStatus;
use EventOS\Modules\Tenancy\Models\Invitation;
use EventOS\Modules\Tenancy\Models\Organization;
use EventOS\Modules\Tenancy\Notifications\InvitationNotification;
use Illuminate\Notifications\AnonymousNotifiable;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

class InvitationTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Notification::fake();
    }

    /** Invites $email and returns the plain token from the sent e-mail. */
    private function invite(Organization $organization, User $admin, string $email, string $role = SystemRoles::STAFF): string
    {
        $this->actingAsUser($admin)
            ->postJson($this->orgUrl($organization, 'invitations'), ['email' => $email, 'role' => $role])
            ->assertCreated();

        $token = null;
        Notification::assertSentTo(new AnonymousNotifiable, InvitationNotification::class, function (InvitationNotification $n, array $channels, AnonymousNotifiable $notifiable) use ($email, &$token) {
            if ($notifiable->routes['mail'] === mb_strtolower($email)) {
                $token = $n->token;

                return true;
            }

            return false;
        });

        return $token;
    }

    public function test_admin_can_invite_and_the_token_is_stored_hashed(): void
    {
        $organization = $this->organization();
        $admin = $this->member($organization);

        $token = $this->invite($organization, $admin, 'Nieuw@Example.com', SystemRoles::EVENT_MANAGER);

        $invitation = Invitation::acrossTenants()->sole();
        $this->assertSame('nieuw@example.com', $invitation->email);
        $this->assertSame(hash('sha256', $token), $invitation->token_hash);
        $this->assertNotSame($token, $invitation->token_hash);
        $this->assertTrue($invitation->expires_at->between(now()->addDays(7)->subMinute(), now()->addDays(7)->addMinute()));
        $this->assertDatabaseHas(AuditLog::class, ['action' => 'invitation.created', 'organization_id' => $organization->id]);

        $this->getJson($this->orgUrl($organization, 'invitations'))
            ->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.status', 'pending')
            ->assertJsonMissingPath('data.0.token_hash');
    }

    public function test_only_members_with_invite_permission_can_invite(): void
    {
        $organization = $this->organization();
        $this->member($organization);

        foreach ([SystemRoles::EVENT_MANAGER, SystemRoles::STAFF] as $role) {
            $this->actingAsUser($this->member($organization, $role))
                ->postJson($this->orgUrl($organization, 'invitations'), ['email' => 'x@example.com', 'role' => SystemRoles::ORGANIZATION_ADMIN])
                ->assertForbidden();
        }
        Notification::assertNothingSent();
    }

    public function test_existing_members_cannot_be_invited_and_reinvites_revoke_older_invitations(): void
    {
        $organization = $this->organization();
        $admin = $this->member($organization);
        $this->member($organization, SystemRoles::STAFF, User::factory()->create(['email' => 'lid@example.com']));

        $this->actingAsUser($admin)
            ->postJson($this->orgUrl($organization, 'invitations'), ['email' => 'lid@example.com', 'role' => SystemRoles::STAFF])
            ->assertStatus(409)->assertJsonPath('code', 'already_member');

        $first = $this->invite($organization, $admin, 'nieuw@example.com');
        $second = $this->invite($organization, $admin, 'nieuw@example.com');

        $this->assertNotSame($first, $second);
        $this->assertSame(1, Invitation::acrossTenants()->whereNull('revoked_at')->count());

        $user = User::factory()->create(['email' => 'nieuw@example.com']);
        $this->actingAsUser($user)->postJson(self::API.'/invitations/accept', ['token' => $first])
            ->assertNotFound()->assertJsonPath('code', 'invitation_invalid');
        $this->postJson(self::API.'/invitations/accept', ['token' => $second])->assertCreated();
    }

    public function test_an_existing_user_can_accept_an_invitation_for_their_email(): void
    {
        $organization = $this->organization();
        $admin = $this->member($organization);
        $token = $this->invite($organization, $admin, 'jan@example.com', SystemRoles::EVENT_MANAGER);
        $jan = User::factory()->create(['email' => 'jan@example.com', 'email_verified_at' => null]);

        $this->actingAsUser($jan)->postJson(self::API.'/invitations/accept', ['token' => $token])
            ->assertCreated()
            ->assertJsonPath('data.organization.id', $organization->uuid)
            ->assertJsonPath('data.membership.role', SystemRoles::EVENT_MANAGER);

        $this->assertNotNull($jan->fresh()->email_verified_at);
        $this->assertNotNull(Invitation::acrossTenants()->sole()->accepted_at);
        $this->assertDatabaseHas(AuditLog::class, ['action' => 'invitation.accepted', 'organization_id' => $organization->id, 'actor_user_id' => $jan->id]);

        $this->getJson($this->orgUrl($organization, 'events'))->assertOk();

        // Single use.
        $this->postJson(self::API.'/invitations/accept', ['token' => $token])->assertNotFound();
    }

    public function test_an_invitation_cannot_be_accepted_by_another_account(): void
    {
        $organization = $this->organization();
        $token = $this->invite($organization, $this->member($organization), 'jan@example.com');
        $mallory = User::factory()->create(['email' => 'mallory@example.com']);

        $this->actingAsUser($mallory)->postJson(self::API.'/invitations/accept', ['token' => $token])
            ->assertForbidden()->assertJsonPath('code', 'invitation_email_mismatch');

        $this->assertFalse($organization->memberships()->where('user_id', $mallory->id)->exists());
    }

    public function test_expired_and_revoked_invitations_are_invalid(): void
    {
        $organization = $this->organization();
        $admin = $this->member($organization);
        $jan = User::factory()->create(['email' => 'jan@example.com']);

        $expired = $this->invite($organization, $admin, 'jan@example.com');
        $this->travel(8)->days();
        $this->actingAsUser($jan)->postJson(self::API.'/invitations/accept', ['token' => $expired])->assertNotFound();
        $this->travelBack();

        $revoked = $this->invite($organization, $admin, 'jan@example.com');
        $invitation = Invitation::acrossTenants()->whereNull('revoked_at')->sole();
        $this->actingAsUser($admin)->deleteJson($this->orgUrl($organization, "invitations/{$invitation->uuid}"))->assertNoContent();
        $this->deleteJson($this->orgUrl($organization, "invitations/{$invitation->uuid}"))
            ->assertStatus(409)->assertJsonPath('code', 'invitation_not_pending');

        $this->actingAsUser($jan)->postJson(self::API.'/invitations/accept', ['token' => $revoked])->assertNotFound();
        $this->assertDatabaseHas(AuditLog::class, ['action' => 'invitation.revoked']);
    }

    public function test_invitations_of_inactive_organizations_cannot_be_accepted(): void
    {
        $organization = $this->organization();
        $token = $this->invite($organization, $this->member($organization), 'jan@example.com');
        $organization->forceFill(['status' => OrganizationStatus::Suspended])->save();

        $this->actingAsUser(User::factory()->create(['email' => 'jan@example.com']))
            ->postJson(self::API.'/invitations/accept', ['token' => $token])->assertNotFound();
    }

    public function test_a_new_user_can_register_through_an_invitation(): void
    {
        $organization = $this->organization(attributes: ['name' => 'Sportclub', 'default_locale' => 'fr']);
        $token = $this->invite($organization, $this->member($organization), 'nieuw@example.com', SystemRoles::EVENT_MANAGER);

        $this->postJson(self::API.'/invitations/preview', ['token' => $token])
            ->assertOk()
            ->assertJsonPath('data.organization.name', 'Sportclub')
            ->assertJsonPath('data.email', 'nieuw@example.com')
            ->assertJsonPath('data.account_exists', false);

        $response = $this->postJson(self::API.'/invitations/register', [
            'token' => $token,
            'name' => 'Nieuwe Collega',
            'password' => 'een-lang-wachtwoord',
            'password_confirmation' => 'een-lang-wachtwoord',
        ])->assertCreated();

        $response->assertJsonPath('data.user.email', 'nieuw@example.com')
            ->assertJsonPath('data.user.email_verified', true)
            ->assertJsonPath('data.membership.role', SystemRoles::EVENT_MANAGER);

        $user = User::query()->where('email', 'nieuw@example.com')->sole();
        $this->assertSame('fr', $user->locale);

        $this->withToken($response->json('auth.token'))->getJson($this->orgUrl($organization))->assertOk();
    }

    public function test_register_through_invitation_is_refused_when_the_account_exists(): void
    {
        $organization = $this->organization();
        $token = $this->invite($organization, $this->member($organization), 'jan@example.com');
        User::factory()->create(['email' => 'jan@example.com']);

        $this->postJson(self::API.'/invitations/register', [
            'token' => $token, 'name' => 'Jan', 'password' => 'een-lang-wachtwoord', 'password_confirmation' => 'een-lang-wachtwoord',
        ])->assertStatus(409)->assertJsonPath('code', 'account_exists');
    }

    public function test_invalid_tokens_are_not_distinguishable(): void
    {
        $this->postJson(self::API.'/invitations/preview', ['token' => str_repeat('a', 64)])
            ->assertNotFound()->assertJsonPath('code', 'invitation_invalid');
        $this->postJson(self::API.'/invitations/preview', ['token' => 'kort'])->assertStatus(422);
    }
}
