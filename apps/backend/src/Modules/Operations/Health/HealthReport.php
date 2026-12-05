<?php

declare(strict_types=1);

namespace EventOS\Modules\Operations\Health;

use EventOS\Modules\Operations\Heartbeats;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * What monitoring needs to know (docs/OPERATIONS.md §3). Counts and ages only: no personal data,
 * no amounts per customer, no configuration values.
 *
 * Status per check: ok | warn | fail. Overall: fail if any check fails, else warn if any warns.
 */
final class HealthReport
{
    public function __construct(private readonly Heartbeats $heartbeats) {}

    /** Liveness: can this instance serve requests (database reachable)? */
    public function alive(): bool
    {
        try {
            DB::select('select 1');

            return true;
        } catch (\Throwable) {
            return false;
        }
    }

    /** @return array{status: string, checks: array<string, array<string, mixed>>} */
    public function detailed(): array
    {
        $checks = [
            'database' => $this->guard(function (): array {
                $start = hrtime(true);
                DB::select('select 1');

                return ['status' => 'ok', 'latency_ms' => round((hrtime(true) - $start) / 1e6, 1)];
            }),
            'cache' => $this->guard(function (): array {
                $key = 'health:'.Str::random(8);
                Cache::put($key, '1', 10);
                $ok = Cache::pull($key) === '1';

                return ['status' => $ok ? 'ok' : 'fail', 'store' => config('cache.default')];
            }),
            'storage' => $this->guard(function (): array {
                $disk = Storage::disk('public');
                $path = '.health-'.Str::random(8);
                $disk->put($path, '1');
                $disk->delete($path);

                return ['status' => 'ok'];
            }),
            'queue' => $this->guard(function (): array {
                $backlog = Queue::size();
                $failed = DB::table('failed_jobs')->count();
                $status = match (true) {
                    $failed > (int) config('eventos.operations.max_failed_jobs') => 'warn',
                    $backlog > (int) config('eventos.operations.max_queue_backlog') => 'warn',
                    default => 'ok',
                };

                return ['status' => $status, 'connection' => config('queue.default'), 'backlog' => $backlog, 'failed_jobs' => $failed];
            }),
            'finance' => $this->guard(function (): array {
                $open = DB::table('financial_discrepancies')->where('status', 'open')->count();

                return ['status' => $open > 0 ? 'warn' : 'ok', 'open_discrepancies' => $open];
            }),
        ];

        foreach ((array) config('eventos.operations.heartbeats') as $name => $maxMinutes) {
            if ((int) $maxMinutes <= 0) {
                continue; // not monitored in this environment
            }
            $checks['heartbeat_'.$name] = $this->guard(function () use ($name, $maxMinutes): array {
                $last = $this->heartbeats->last((string) $name);
                if ($last === null) {
                    return ['status' => 'fail', 'last' => null];
                }
                $age = (int) $last['beat_at']->diffInMinutes(now(), true);

                return ['status' => $age > (int) $maxMinutes ? 'fail' : 'ok', 'last' => $last['beat_at']->toIso8601ZuluString(), 'age_minutes' => $age, 'max_minutes' => (int) $maxMinutes];
            });
        }

        $statuses = array_column($checks, 'status');
        $status = in_array('fail', $statuses, true) ? 'fail' : (in_array('warn', $statuses, true) ? 'warn' : 'ok');

        return ['status' => $status, 'checks' => $checks];
    }

    /**
     * @param  callable(): array<string, mixed>  $check
     * @return array<string, mixed>
     */
    private function guard(callable $check): array
    {
        try {
            return $check();
        } catch (\Throwable $e) {
            // The exception class only: messages can contain hosts or credentials.
            return ['status' => 'fail', 'error' => class_basename($e)];
        }
    }
}
