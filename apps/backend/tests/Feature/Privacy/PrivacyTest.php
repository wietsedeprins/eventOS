<?php

namespace Tests\Feature\Privacy;

use EventOS\Modules\Identity\Authorization\SystemRoles;
use EventOS\Modules\Identity\Database\Factories\VisitorFactory;
use EventOS\Modules\Identity\Models\User;
use EventOS\Modules\Identity\Models\Visitor;
use EventOS\Modules\Ledger\Models\JournalEntry;
use EventOS\Modules\Wallet\Models\Wallet;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Concerns\InteractsWithPayments;
use Tests\TestCase;

/** GDPR: data export, erasure without losing financial records, access register, retention. */
class PrivacyTest extends TestCase
{
    use InteractsWithPayments;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpCashless();
    }

    private function visitor(): Visitor
    {
        return Visitor::query()->findOrFail($this->wallet->visitor_id);
    }

    private function spendAll(int $amount): void
    {
        $cashier = $this->member($this->org);
        $this->asUser($cashier, 'POST', $this->salesUrl(), ['wallet' => $this->wallet->uuid, 'items' => [$this->line($amount, 1, '21', 0, 'Pils')]], self::key())->assertCreated();
        $this->assertSame(0, $this->available());
    }

    public function test_a_visitor_downloads_everything_held_about_them(): void
    {
        $this->topUpOnline(2500);

        $response = $this->asVisitor($this->visitorToken, 'GET', self::API.'/visitor/me/export')->assertOk();
        $this->assertStringContainsString('attachment', (string) $response->headers->get('Content-Disposition'));
        $response->assertJsonPath('format', 'eventos-visitor-export/1')
            ->assertJsonPath('profile.email', $this->visitor()->email)
            ->assertJsonPath('wallets.0.id', $this->wallet->uuid);
        $this->assertNotEmpty($response->json('devices'));
        $this->assertNotEmpty($response->json('wallets.0.transactions'));
        $this->assertStringNotContainsString('password', strtolower(json_encode($response->json('profile'))));
        $this->assertDatabaseHas('personal_data_access_logs', ['subject_uuid' => $this->visitor()->uuid, 'action' => 'export', 'actor_type' => 'visitor']);
    }

    public function test_erasure_is_refused_while_money_is_still_owed(): void
    {
        $this->topUpOnline(1000);

        $this->asVisitor($this->visitorToken, 'DELETE', self::API.'/visitor/me', ['password' => 'wrong-password'])
            ->assertUnprocessable()->assertJsonPath('code', 'invalid_password');
        $this->asVisitor($this->visitorToken, 'DELETE', self::API.'/visitor/me', ['password' => VisitorFactory::PASSWORD])
            ->assertConflict()->assertJsonPath('code', 'wallet_balance_remaining');
        $this->assertNull($this->visitor()->anonymized_at);
    }

    public function test_erasure_anonymises_the_visitor_and_keeps_the_financial_records(): void
    {
        $this->topUpOnline(1000);
        $this->spendAll(1000);
        $visitor = $this->visitor();
        $entries = JournalEntry::acrossTenants()->count();

        $this->asVisitor($this->visitorToken, 'DELETE', self::API.'/visitor/me', ['password' => VisitorFactory::PASSWORD])->assertNoContent();

        $visitor->refresh();
        $this->assertNotNull($visitor->anonymized_at);
        $this->assertSame('Verwijderde bezoeker', $visitor->name);
        $this->assertStringEndsWith('@invalid.eventos', $visitor->email);
        $this->assertSame(0, DB::table('visitor_devices')->where('visitor_id', $visitor->id)->count());
        $this->assertSame(0, DB::table('visitor_refresh_tokens')->count());
        $this->assertSame($entries, JournalEntry::acrossTenants()->count());
        $this->assertTrue(Wallet::acrossTenants()->whereKey($this->wallet->id)->exists());
        $this->assertDatabaseHas('audit_logs', ['action' => 'privacy.visitor_erased']);

        // The old session no longer works.
        $this->asVisitor($this->visitorToken, 'GET', self::API.'/visitor/me')->assertUnauthorized();
    }

    public function test_organizer_access_to_visitor_data_is_registered_within_the_tenant(): void
    {
        $manager = $this->member($this->org, SystemRoles::STAFF);
        $this->assign($this->liveEvent, $manager, SystemRoles::EVENT_EVENT_MANAGER);

        $this->asUser($manager, 'GET', $this->eventUrl('wallets'))->assertOk();
        $this->asUser($manager, 'GET', $this->eventUrl('wallets/'.$this->wallet->uuid))->assertOk();
        $this->asUser($manager, 'GET', $this->eventUrl('wallets/'.$this->wallet->uuid.'/transactions'))->assertOk();

        $logs = DB::table('personal_data_access_logs')->where('actor_type', 'user')->where('actor_id', $manager->id)->get();
        $this->assertSame(['list', 'view', 'view'], $logs->pluck('action')->all());
        $this->assertSame([$this->org->id], $logs->pluck('organization_id')->unique()->values()->all());
        $this->assertSame($this->visitor()->uuid, $logs[1]->subject_uuid);

        // Another organization's manager reaches nothing and leaves no trace about this visitor.
        $other = $this->organization();
        $outsider = $this->member($other);
        $this->asUser($outsider, 'GET', $this->eventUrl('wallets/'.$this->wallet->uuid))->assertNotFound();
        $this->assertSame(0, DB::table('personal_data_access_logs')->where('actor_id', $outsider->id)->count());
    }

    public function test_the_access_register_is_platform_admin_only(): void
    {
        $manager = $this->member($this->org);
        $this->asUser($manager, 'GET', $this->eventUrl('wallets/'.$this->wallet->uuid))->assertOk();

        $this->asUser($manager, 'GET', self::API.'/admin/privacy/access-log')->assertNotFound();

        $admin = User::factory()->platformAdmin()->create();
        $this->asUser($admin, 'GET', self::API.'/admin/privacy/access-log?subject_type=visitor&subject='.$this->visitor()->uuid)
            ->assertOk()
            ->assertJsonPath('data.0.action', 'view')
            ->assertJsonPath('data.0.organization.id', $this->org->uuid)
            ->assertJsonPath('data.0.actor.id', $manager->uuid);
    }

    private function insertAudit(\DateTimeInterface $at, string $ip): void
    {
        DB::table('audit_logs')->insert([
            'uuid' => (string) Str::uuid(), 'actor_type' => 'system',
            'action' => $at < now()->subYear() ? 'test.old' : 'test.recent', 'ip' => $ip, 'user_agent' => 'Test', 'created_at' => $at,
        ]);
    }

    public function test_audit_records_stay_append_only_except_for_ip_minimisation(): void
    {
        $this->insertAudit(now()->subMonths(13), '203.0.113.9');
        $row = DB::table('audit_logs')->where('action', 'test.old');

        foreach ([['action' => 'tampered'], ['ip' => '198.51.100.1'], ['ip' => null, 'user_agent' => null, 'action' => 'tampered']] as $change) {
            try {
                (clone $row)->update($change);
                $this->fail('Update allowed: '.json_encode($change));
            } catch (QueryException $e) {
                $this->assertStringContainsString('append-only', $e->getMessage());
            }
        }
        try {
            (clone $row)->delete();
            $this->fail('Delete allowed');
        } catch (QueryException $e) {
            $this->assertStringContainsString('append-only', $e->getMessage());
        }

        $this->assertSame(1, (clone $row)->update(['ip' => null, 'user_agent' => null]));
    }

    public function test_retention_prunes_old_personal_data_but_not_financial_records(): void
    {
        $this->topUpOnline(500);
        $entries = JournalEntry::acrossTenants()->count();
        DB::table('personal_data_access_logs')->insert([
            ['actor_type' => 'user', 'actor_id' => 1, 'subject_type' => 'visitor', 'action' => 'view', 'context' => 'test', 'records' => 1, 'occurred_at' => now()->subMonths(30)],
            ['actor_type' => 'user', 'actor_id' => 1, 'subject_type' => 'visitor', 'action' => 'view', 'context' => 'test', 'records' => 1, 'occurred_at' => now()->subMonth()],
        ]);
        $this->insertAudit(now()->subMonths(13), '203.0.113.9');
        $this->insertAudit(now()->subMonth(), '203.0.113.10');

        $this->artisan('eventos:privacy:prune', ['--dry-run' => true])->assertSuccessful();
        $this->assertSame(2, DB::table('personal_data_access_logs')->count());

        $this->artisan('eventos:privacy:prune')->assertSuccessful();
        $this->assertSame(1, DB::table('personal_data_access_logs')->count());
        $this->assertNull(DB::table('audit_logs')->where('action', 'test.old')->value('ip'));
        $this->assertSame('203.0.113.10', DB::table('audit_logs')->where('action', 'test.recent')->value('ip'));
        $this->assertSame(1, DB::table('audit_logs')->where('action', 'test.old')->count());
        $this->assertSame($entries, JournalEntry::acrossTenants()->count());
        $this->assertNotNull(DB::table('operations_heartbeats')->where('name', 'privacy_prune')->value('beat_at'));
    }

    public function test_inactive_visitors_are_only_anonymised_with_a_sane_period_and_never_with_money_owed(): void
    {
        $this->topUpOnline(700);
        $owing = $this->visitor();
        $idle = Visitor::factory()->create(['created_at' => now()->subYears(3)]);
        Visitor::query()->whereKey($owing->id)->update(['last_login_at' => now()->subYears(3)]);

        config(['eventos.privacy.visitor_inactive_months' => 0]);
        $this->artisan('eventos:privacy:prune')->assertExitCode(2);
        $this->assertNull($idle->fresh()->anonymized_at);

        config(['eventos.privacy.visitor_inactive_months' => 24]);
        $this->artisan('eventos:privacy:prune')->assertSuccessful();
        $this->assertNotNull($idle->fresh()->anonymized_at);
        $this->assertNull($owing->fresh()->anonymized_at, 'a visitor with a balance is kept until paid back');
    }
}
