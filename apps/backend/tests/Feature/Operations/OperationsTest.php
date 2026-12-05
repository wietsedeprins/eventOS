<?php

namespace Tests\Feature\Operations;

use EventOS\Modules\Operations\Heartbeats;
use EventOS\Modules\Operations\Readiness\ReadinessCheck;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Tests\TestCase;

/** Health report, heartbeats and the production readiness check (docs/OPERATIONS.md). */
class OperationsTest extends TestCase
{
    private const TOKEN = 'health-token-0123456789-abcdefghijklmnop';

    private function beatAll(): void
    {
        foreach (array_keys(config('eventos.operations.heartbeats')) as $name) {
            app(Heartbeats::class)->beat($name);
        }
    }

    public function test_liveness_is_public_and_reveals_nothing(): void
    {
        config(['eventos.operations.health_token' => self::TOKEN]);

        $this->getJson('/api/v1/health')->assertOk()->assertExactJson(['status' => 'ok']);
        // A wrong token gets the same public answer: nothing confirms that a token exists.
        $this->getJson('/api/v1/health', ['X-Health-Token' => 'wrong'])->assertOk()->assertExactJson(['status' => 'ok']);
    }

    public function test_without_a_configured_token_details_are_never_shown(): void
    {
        config(['eventos.operations.health_token' => '']);

        $this->getJson('/api/v1/health', ['X-Health-Token' => ''])->assertExactJson(['status' => 'ok']);
    }

    public function test_the_detailed_report_shows_checks_and_heartbeats(): void
    {
        config(['eventos.operations.health_token' => self::TOKEN]);
        $this->beatAll();

        $report = $this->getJson('/api/v1/health', ['X-Health-Token' => self::TOKEN])->assertOk()->json();

        $this->assertSame('ok', $report['status']);
        foreach (['database', 'cache', 'storage', 'queue', 'finance', 'heartbeat_scheduler', 'heartbeat_backup', 'heartbeat_reconciliation', 'heartbeat_privacy_prune', 'heartbeat_restore_test'] as $check) {
            $this->assertSame('ok', $report['checks'][$check]['status'], $check);
        }
    }

    public function test_a_heartbeat_with_a_zero_limit_is_not_monitored(): void
    {
        config(['eventos.operations.health_token' => self::TOKEN, 'eventos.operations.heartbeats.restore_test' => 0]);
        $this->beatAll();
        DB::table('operations_heartbeats')->where('name', 'restore_test')->delete();

        $report = $this->getJson('/api/v1/health', ['X-Health-Token' => self::TOKEN])->assertOk()->json();
        $this->assertArrayNotHasKey('heartbeat_restore_test', $report['checks']);
    }

    public function test_a_stale_or_missing_heartbeat_fails_the_report_with_503(): void
    {
        config(['eventos.operations.health_token' => self::TOKEN]);
        $this->beatAll();
        DB::table('operations_heartbeats')->where('name', 'backup')->update(['beat_at' => now()->subHours(30)]);

        $report = $this->getJson('/api/v1/health', ['X-Health-Token' => self::TOKEN])->assertStatus(503)->json();
        $this->assertSame('fail', $report['status']);
        $this->assertSame('fail', $report['checks']['heartbeat_backup']['status']);

        DB::table('operations_heartbeats')->where('name', 'backup')->delete();
        $this->getJson('/api/v1/health', ['X-Health-Token' => self::TOKEN])->assertStatus(503)->assertJsonPath('checks.heartbeat_backup.last', null);
    }

    public function test_open_financial_discrepancies_and_failed_jobs_raise_a_warning(): void
    {
        config(['eventos.operations.health_token' => self::TOKEN]);
        $this->beatAll();
        DB::table('failed_jobs')->insert(['uuid' => (string) Str::uuid(), 'connection' => 'database', 'queue' => 'default', 'payload' => '{}', 'exception' => 'x', 'failed_at' => now()]);

        $this->getJson('/api/v1/health', ['X-Health-Token' => self::TOKEN])->assertOk()
            ->assertJsonPath('status', 'warn')
            ->assertJsonPath('checks.queue.failed_jobs', 1);
    }

    public function test_the_heartbeat_command_records_details_without_free_keys(): void
    {
        $this->artisan('eventos:ops:heartbeat', ['name' => 'backup', '--detail' => ['size_bytes=1234', 'Bad Key=x']])->assertSuccessful();
        $this->artisan('eventos:ops:heartbeat', ['name' => 'anything'])->assertExitCode(2);

        $this->assertSame(['size_bytes' => '1234'], app(Heartbeats::class)->last('backup')['details']);
    }

    public function test_the_daily_reconciliation_beats_and_alerts_on_discrepancies(): void
    {
        $this->organization();
        Log::spy();

        $this->artisan('eventos:finance:maintain', ['--reconcile' => true])->assertSuccessful();

        $last = app(Heartbeats::class)->last('reconciliation');
        $this->assertNotNull($last);
        $this->assertSame(0, $last['details']['discrepancies']);
        Log::shouldNotHaveReceived('critical');
    }

    public function test_the_launch_check_fails_on_an_unsafe_configuration(): void
    {
        config(['app.env' => 'production', 'app.debug' => true, 'eventos.payments.providers.sandbox.enabled' => true]);

        $results = collect(app(ReadinessCheck::class)->run())->keyBy('check');

        $this->assertSame('fail', $results['APP_DEBUG uit']['status']);
        $this->assertSame('fail', $results['Sandbox-betalingen uit']['status']);
        $this->artisan('eventos:launch:check')->assertExitCode(1);
    }

    public function test_the_launch_check_passes_on_a_production_configuration_and_never_prints_secrets(): void
    {
        $secret = 'Zx9-very-long-database-password-42';
        config([
            'app.env' => 'production', 'app.debug' => false, 'app.url' => 'https://api.eventos.example',
            'eventos.portal_url' => 'https://portaal.eventos.example',
            'session.secure' => true, 'session.http_only' => true, 'session.same_site' => 'lax', 'session.driver' => 'database',
            'sanctum.stateful' => ['portaal.eventos.example', 'admin.eventos.example'],
            'eventos.admin_ip_allowlist' => '10.0.0.0/8',
            'eventos.payments.providers.sandbox.enabled' => false, 'eventos.payments.default' => 'mollie',
            'eventos.snapshot_signing_key' => 'set',
            'database.connections.'.config('database.default').'.username' => 'eventos',
            'database.connections.'.config('database.default').'.password' => $secret,
            'queue.default' => 'redis', 'cache.default' => 'redis', 'mail.default' => 'smtp',
            'logging.default' => 'stderr',
            'eventos.operations.backup_recipient' => 'age1example',
            'eventos.operations.health_token' => self::TOKEN,
            'eventos.white_label.tls_ask_token' => str_repeat('t', 40),
        ]);

        $results = app(ReadinessCheck::class)->run();
        $notPassing = array_values(array_filter($results, fn ($r) => $r['status'] !== 'pass'));

        $this->assertSame([], $notPassing);
        $this->artisan('eventos:launch:check', ['--json' => true])->assertSuccessful()->doesntExpectOutputToContain($secret);
    }
}
