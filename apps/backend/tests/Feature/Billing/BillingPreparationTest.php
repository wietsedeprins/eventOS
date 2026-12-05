<?php

namespace Tests\Feature\Billing;

use EventOS\Modules\Audit\Models\AuditLog;
use EventOS\Modules\Billing\Actions\ChangeSubscription;
use EventOS\Modules\Billing\Enums\SubscriptionStatus;
use EventOS\Modules\Billing\Models\InvoiceDraft;
use EventOS\Modules\Billing\Models\Plan;
use EventOS\Modules\Billing\Models\Subscription;
use EventOS\Modules\Billing\Models\UsageDay;
use EventOS\Modules\Identity\Models\User;
use EventOS\Modules\Identity\Models\Visitor;
use EventOS\Modules\Tenancy\Enums\OrganizationStatus;
use EventOS\Modules\Tenancy\Models\Organization;
use Illuminate\Support\Carbon;
use Tests\Concerns\InteractsWithPayments;
use Tests\TestCase;

/**
 * Billing preparation, usage statistics, customer status and financial totals. Drafts are
 * never sent; approved drafts are immutable; every change is explicit and audited.
 */
class BillingPreparationTest extends TestCase
{
    use InteractsWithPayments;

    private User $platformAdmin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpCashless();
        // A festival running all of 2027, so the dates below are deterministic.
        $this->liveEvent->forceFill(['starts_at' => '2027-01-01 00:00:00', 'ends_at' => '2027-12-31 23:00:00'])->saveQuietly();
        $this->platformAdmin = User::factory()->platformAdmin()->create();
        $this->at('2027-02-11 09:00:00');
    }

    /** Travels in time and signs the visitor in again (access tokens are short-lived). */
    private function at(string $utc): void
    {
        $this->travelTo(Carbon::parse($utc, 'UTC'));
        $this->visitorToken = $this->visitorSession(Visitor::query()->findOrFail($this->wallet->visitor_id))['auth']['access_token'];
    }

    private function plan(array $attributes = []): Plan
    {
        return Plan::query()->create($attributes + [
            'key' => 'p_'.uniqid(), 'name' => 'Festival', 'price_monthly' => 3100, 'currency' => 'EUR',
            'trial_days' => 0, 'limits' => [], 'modules' => null, 'transaction_fee_bps' => 100, 'is_active' => true,
        ]);
    }

    private function subscribe(Organization $org, Plan $plan, ?SubscriptionStatus $status = null): Subscription
    {
        return app(ChangeSubscription::class)->handle($org, $plan, $status);
    }

    private function admin(string $method, string $uri, array $data = [])
    {
        return $this->actingAsUser($this->platformAdmin)->json($method, self::API.'/admin/'.ltrim($uri, '/'), $data);
    }

    public function test_a_month_is_charged_pro_rata_with_the_transaction_fee_on_the_net_pos_volume(): void
    {
        $this->subscribe($this->org, $this->plan());

        $this->at('2027-02-15 12:00:00');
        $this->topUpOnline(10000);
        $this->buy([$this->sale(2500)]);

        $this->at('2027-03-10 08:00:00');
        $this->admin('POST', 'invoices/prepare', ['period' => '2027-02'])
            ->assertOk()->assertJson(['data' => ['created' => 1, 'updated' => 0, 'skipped_approved' => 0]]);

        $draft = $this->admin('GET', 'invoices?period=2027-02')->assertOk()
            ->assertJsonPath('meta.totals.draft', 1993 + 25)
            ->json('data.0');
        $this->assertSame('draft', $draft['status']);
        // 11–28 Feb = 18 of 28 days of 31.00 → 19.93; 1 % of 25.00 → 0.25.
        $this->assertSame([['plan', 1993], ['transaction_fee', 25]], array_map(fn ($l) => [$l['kind'], $l['amount']], $draft['lines']));
        $this->assertStringContainsString('18/28 dagen', $draft['lines'][0]['description']);

        $detail = $this->admin('GET', "invoices/{$draft['id']}")->assertOk()->json('data.basis');
        $this->assertSame(2500, $detail['segments'][0]['pos_volume']);
    }

    public function test_trial_days_are_free_and_a_plan_change_splits_the_month(): void
    {
        $this->subscribe($this->org, $this->plan(['trial_days' => 7, 'transaction_fee_bps' => 0])); // trial until 18 Feb 09:00
        $this->at('2027-02-21 09:00:00');
        $this->subscribe($this->org, $this->plan(['name' => 'Groot', 'price_monthly' => 28000, 'transaction_fee_bps' => 0]));

        $this->at('2027-03-02 08:00:00');
        $this->admin('POST', 'invoices/prepare', ['period' => '2027-02'])->assertOk();
        $lines = $this->admin('GET', 'invoices?period=2027-02')->json('data.0.lines');

        // 18 Feb 09:00 → 21 Feb 09:00 = 3 days of 31.00; 21 Feb → 1 Mar = 8 days (started) of 280.00.
        $this->assertSame([332, 8000], array_column($lines, 'amount'));
    }

    public function test_adjustments_are_kept_on_recompute_and_an_approved_draft_is_final(): void
    {
        $this->subscribe($this->org, $this->plan(['transaction_fee_bps' => 0]));
        $this->at('2027-03-01 06:00:00');
        $this->admin('POST', 'invoices/prepare', ['period' => '2027-02']);
        $id = $this->admin('GET', 'invoices?period=2027-02')->json('data.0.id');

        $this->admin('POST', "invoices/{$id}/adjustments", ['description' => 'Korting partner', 'amount' => -500])
            ->assertUnprocessable()->assertJsonValidationErrors('reason');
        $this->admin('POST', "invoices/{$id}/adjustments", ['description' => 'Korting partner', 'amount' => -500, 'reason' => 'Afspraak sales 12/01'])
            ->assertCreated()->assertJsonPath('data.total.amount', 1993 - 500);

        $this->admin('POST', 'invoices/prepare', ['period' => '2027-02'])->assertJsonPath('data.updated', 1);
        $this->admin('GET', "invoices/{$id}")->assertJsonPath('data.total.amount', 1493)->assertJsonCount(2, 'data.lines');

        $this->admin('POST', "invoices/{$id}/approve", ['external_reference' => 'F2027-0042'])
            ->assertOk()->assertJsonPath('data.status', 'approved')->assertJsonPath('data.external_reference', 'F2027-0042');

        $this->admin('POST', 'invoices/prepare', ['period' => '2027-02'])->assertJsonPath('data.skipped_approved', 1);
        $this->admin('POST', "invoices/{$id}/adjustments", ['description' => 'x', 'amount' => 100, 'reason' => 'y'])->assertStatus(409)->assertJsonPath('code', 'draft_not_editable');
        $this->admin('POST', "invoices/{$id}/approve")->assertStatus(409);
        $this->assertSame(1493, InvoiceDraft::acrossTenants()->where('uuid', $id)->value('total'));

        // Voiding is explicit, with a reason; then the month can be prepared again.
        $this->admin('POST', "invoices/{$id}/void")->assertUnprocessable();
        $this->admin('POST', "invoices/{$id}/void", ['reason' => 'Verkeerde klant gefactureerd'])->assertOk()->assertJsonPath('data.status', 'void');
        $this->admin('POST', 'invoices/prepare', ['period' => '2027-02'])->assertJsonPath('data.created', 1);

        $this->assertSame(
            ['billing.draft_created', 'billing.draft_adjusted', 'billing.draft_recomputed', 'billing.draft_approved', 'billing.draft_voided', 'billing.draft_created'],
            AuditLog::query()->where('action', 'like', 'billing.draft\\_%')->orderBy('id')->pluck('action')->all(),
        );
    }

    public function test_a_month_can_only_be_approved_after_it_ended_and_a_future_month_not_prepared(): void
    {
        $this->subscribe($this->org, $this->plan());
        $this->admin('POST', 'invoices/prepare', ['period' => '2027-03'])->assertUnprocessable()->assertJsonPath('code', 'period_in_future');
        $this->admin('POST', 'invoices/prepare', ['period' => '2027-02'])->assertOk()->assertJsonPath('data.created', 1);
        $id = $this->admin('GET', 'invoices?period=2027-02')->json('data.0.id');

        $this->admin('POST', "invoices/{$id}/approve")->assertUnprocessable()->assertJsonPath('code', 'period_not_ended');
    }

    public function test_a_customer_in_trial_the_whole_month_gets_no_draft(): void
    {
        $this->subscribe($this->org, $this->plan(['trial_days' => 30]));
        $this->at('2027-03-01 06:00:00');

        $this->admin('POST', 'invoices/prepare', ['period' => '2027-02'])->assertJson(['data' => ['created' => 0, 'without_charges' => 1]]);
        $this->assertSame(0, InvoiceDraft::acrossTenants()->count());
    }

    public function test_the_export_holds_approved_lines_only_and_neutralises_formulas(): void
    {
        $this->org->forceFill(['name' => '=HYPERLINK("http://evil")', 'vat_number' => 'BE0123456789'])->save();
        $this->subscribe($this->org, $this->plan(['transaction_fee_bps' => 0]));
        $other = $this->organization(attributes: ['name' => 'Concept BV']);
        $this->subscribe($other, $this->plan(['transaction_fee_bps' => 0]));
        $this->at('2027-03-01 06:00:00');
        $this->admin('POST', 'invoices/prepare', ['period' => '2027-02']);
        $mine = InvoiceDraft::acrossTenants()->where('organization_id', $this->org->id)->sole();
        $this->admin('POST', "invoices/{$mine->uuid}/approve")->assertOk();

        $csv = $this->admin('GET', 'invoices/export?period=2027-02')->assertOk()->streamedContent();
        $rows = array_map('str_getcsv', array_filter(explode("\n", trim($csv))));

        $this->assertCount(2, $rows); // header + one line
        $this->assertSame("'=HYPERLINK(\"http://evil\")", $rows[1][3]);
        $this->assertSame(['plan', '1993', 'BE0123456789'], [$rows[1][7], $rows[1][11], $rows[1][5]]);
        $this->assertStringNotContainsString('Concept BV', $csv);
    }

    public function test_usage_is_recorded_per_day_idempotently(): void
    {
        $this->topUpOnline(5000);
        $this->buy([$this->sale(1200)]);
        $this->buy([$this->sale(800)]);

        $this->at('2027-02-12 03:00:00');
        $this->artisan('eventos:usage:snapshot')->assertSuccessful();
        $this->artisan('eventos:usage:snapshot', ['--date' => '2027-02-11'])->assertSuccessful();

        $row = UsageDay::acrossTenants()->where('organization_id', $this->org->id)->sole();
        // The wallet itself was created in setUp, before 11 February.
        $this->assertSame(['2027-02-11', 2, 2000, 5000, 0, 1, 1], [
            $row->day->toDateString(), $row->sales_count, $row->sales_volume, $row->topup_volume, $row->wallets_created, $row->events_live, $row->terminals,
        ]);

        $admin = $this->member($this->org);
        $this->actingAsUser($admin)->getJson($this->orgUrl($this->org, 'usage?days=7'))
            ->assertOk()->assertJsonPath('data.totals.sales_volume', 2000)->assertJsonPath('data.series.6.day', '2027-02-11')->assertJsonPath('data.series.6.recorded', true);
    }

    public function test_trials_end_free_plans_become_active_paid_plans_past_due(): void
    {
        $free = $this->organization();
        $this->subscribe($free, $this->plan(['price_monthly' => 0, 'trial_days' => 14]));
        $this->subscribe($this->org, $this->plan(['trial_days' => 14]));

        $this->artisan('eventos:billing:expire-trials')->assertSuccessful();
        $this->assertSame(SubscriptionStatus::Trialing, Subscription::acrossTenants()->where('organization_id', $this->org->id)->whereNull('ended_at')->value('status'));

        $this->travelTo(now()->addDays(15));
        $this->artisan('eventos:billing:expire-trials')->expectsOutput('Trials ended: 2')->assertSuccessful();
        $this->assertSame(SubscriptionStatus::Active, Subscription::acrossTenants()->where('organization_id', $free->id)->whereNull('ended_at')->value('status'));
        $this->assertSame(SubscriptionStatus::PastDue, Subscription::acrossTenants()->where('organization_id', $this->org->id)->whereNull('ended_at')->value('status'));
        $this->assertSame(2, AuditLog::query()->where('action', 'subscription.trial_ended')->count());
    }

    public function test_the_customer_overview_shows_the_commercial_status_and_filters_on_it(): void
    {
        $plan = $this->plan(['price_monthly' => 9900]);
        $this->subscribe($this->org, $plan); // active
        $trial = $this->organization(attributes: ['name' => 'Trial vzw']);
        $this->subscribe($trial, $this->plan(['trial_days' => 30]));
        $late = $this->organization(attributes: ['name' => 'Late bv']);
        $this->subscribe($late, $plan, SubscriptionStatus::PastDue);
        $this->organization(attributes: ['name' => 'Zonder plan']);
        $this->organization(OrganizationStatus::Pending, ['name' => 'Nieuw']);
        $suspended = $this->organization(OrganizationStatus::Suspended, ['name' => 'Geschorst']);
        $this->subscribe($suspended, $plan);

        $response = $this->admin('GET', 'customers?limit=50')->assertOk();
        $byName = collect($response->json('data'))->keyBy('name');
        $this->assertSame('active', $byName[$this->org->name]['customer_status']);
        $this->assertSame(['trial', 'past_due', 'no_plan', 'onboarding', 'suspended'], [
            $byName['Trial vzw']['customer_status'], $byName['Late bv']['customer_status'], $byName['Zonder plan']['customer_status'],
            $byName['Nieuw']['customer_status'], $byName['Geschorst']['customer_status'],
        ]);
        $this->assertSame(9900, $byName['Late bv']['mrr']['amount']);
        $this->assertSame(0, $byName['Geschorst']['mrr']['amount']);
        $this->assertSame(1, $response->json('meta.status_counts.no_plan'));

        $this->admin('GET', 'customers?status=past_due')->assertJsonCount(1, 'data')->assertJsonPath('data.0.name', 'Late bv');
        $this->admin('GET', 'customers?search=trial')->assertJsonCount(1, 'data');

        $this->admin('GET', "customers/{$late->uuid}")->assertOk()
            ->assertJsonPath('data.customer_status', 'past_due')
            ->assertJsonPath('data.subscription.plan.price_monthly.amount', 9900)
            ->assertJsonCount(7, 'data.modules')
            ->assertJsonCount(30, 'data.usage.series');

        $this->admin('GET', 'finance')->assertOk()
            ->assertJsonPath('data.recurring.mrr', 9900 * 2)
            ->assertJsonPath('data.recurring.arr', 9900 * 24)
            ->assertJsonPath('data.recurring.past_due_mrr', 9900);
    }

    public function test_subscription_status_changes_follow_the_allowed_transitions(): void
    {
        $this->subscribe($this->org, $this->plan());
        $url = "organizations/{$this->org->uuid}/subscription/status";

        $this->admin('POST', $url, ['status' => 'trialing', 'reason' => 'x'])->assertUnprocessable();
        $this->admin('POST', $url, ['status' => 'past_due', 'reason' => 'Factuur januari onbetaald'])->assertOk()->assertJsonPath('data.status', 'past_due');
        $this->admin('POST', $url, ['status' => 'past_due', 'reason' => 'nogmaals'])->assertUnprocessable()->assertJsonPath('code', 'invalid_status_transition');
        $this->admin('POST', $url, ['status' => 'active', 'reason' => 'Betaald op 14/02'])->assertOk();

        $log = AuditLog::query()->where('action', 'subscription.status_changed')->orderBy('id')->get();
        $this->assertSame([['active', 'past_due'], ['past_due', 'active']], $log->map(fn ($l) => [$l->metadata['from'], $l->metadata['to']])->all());
        $this->admin('POST', "organizations/{$this->organization()->uuid}/subscription/status", ['status' => 'active', 'reason' => 'x'])
            ->assertUnprocessable()->assertJsonPath('code', 'no_subscription');
    }
}
