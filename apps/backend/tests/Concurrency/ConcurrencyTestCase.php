<?php

namespace Tests\Concurrency;

use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Real concurrency: requests run in parallel OS processes against a real MariaDB database,
 * so row locks, unique indexes and transactions are exercised for real (RefreshDatabase
 * would wrap everything in one invisible transaction).
 *
 * Needs a database the test user may migrate (default eventos_concurrency, override with
 * CONCURRENCY_DB_DATABASE). Without it the tests are skipped, unless
 * CONCURRENCY_TESTS_REQUIRED=1 (CI), then they fail.
 */
abstract class ConcurrencyTestCase extends BaseTestCase
{
    protected const API = '/api/v1';

    protected const SANDBOX_SECRET = 'concurrency-test-webhook-secret-0123456789';

    private static bool $migrated = false;

    protected function setUp(): void
    {
        parent::setUp();

        $database = (string) (getenv('CONCURRENCY_DB_DATABASE') ?: 'eventos_concurrency');
        config([
            'database.connections.mariadb.database' => $database,
            'eventos.payments.providers.sandbox.webhook_secret' => self::SANDBOX_SECRET,
        ]);
        DB::purge('mariadb');

        try {
            DB::connection()->getPdo();
        } catch (Throwable $e) {
            if (getenv('CONCURRENCY_TESTS_REQUIRED') === '1') {
                $this->fail("Concurrency database [{$database}] not reachable: {$e->getMessage()}");
            }
            $this->markTestSkipped("Concurrency database [{$database}] not available.");
        }

        if (! self::$migrated) {
            Artisan::call('migrate:fresh', ['--force' => true, '--seed' => true]);
            self::$migrated = true;
        }
    }

    /**
     * Send all requests at the same moment from separate processes.
     *
     * @param  list<array{method: string, uri: string, headers?: array<string, string>, body?: string|array<mixed>}>  $requests
     * @return list<array{status: int, body: mixed}>
     */
    protected function concurrently(array $requests): array
    {
        $start = microtime(true) + 2.5; // all workers booted by then
        $env = array_merge(getenv(), [
            'DB_DATABASE' => (string) config('database.connections.mariadb.database'),
            'EVENTOS_SANDBOX_WEBHOOK_SECRET' => self::SANDBOX_SECRET,
            'APP_KEY' => (string) config('app.key'),
        ]);

        $processes = [];
        foreach ($requests as $i => $request) {
            $body = $request['body'] ?? '';
            $job = base64_encode(json_encode([
                'start' => $start,
                'method' => $request['method'],
                'uri' => $request['uri'],
                'headers' => $request['headers'] ?? [],
                'body' => is_array($body) ? json_encode($body) : $body,
            ], JSON_THROW_ON_ERROR));

            $process = proc_open([PHP_BINARY, __DIR__.'/worker.php', $job], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, base_path(), $env);
            $this->assertIsResource($process, "Worker {$i} did not start.");
            $processes[$i] = [$process, $pipes];
        }

        $results = [];
        foreach ($processes as $i => [$process, $pipes]) {
            $out = stream_get_contents($pipes[1]);
            $err = stream_get_contents($pipes[2]);
            fclose($pipes[1]);
            fclose($pipes[2]);
            $code = proc_close($process);

            $decoded = json_decode((string) $out, true);
            $this->assertSame(0, $code, "Worker {$i} exited with {$code}: {$err}{$out}");
            $this->assertIsArray($decoded, "Worker {$i} gave no JSON: {$err}{$out}");
            $results[] = $decoded;
        }

        $this->assertLessThan($start + 30, microtime(true));

        return $results;
    }

    /** @param  list<array{status: int, body: mixed}>  $results @return array<int, int> */
    protected static function statuses(array $results): array
    {
        $counts = array_count_values(array_column($results, 'status'));
        ksort($counts);

        return $counts;
    }
}
