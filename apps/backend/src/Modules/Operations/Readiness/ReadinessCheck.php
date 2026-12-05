<?php

declare(strict_types=1);

namespace EventOS\Modules\Operations\Readiness;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Production readiness of the configuration (docs/GO-LIVE.md). Every check is a fact about
 * this environment, not about the code: run it on staging and production before go-live and
 * after every configuration change. Values of secrets are never printed, only whether they
 * are set and strong enough.
 *
 * Levels: fail = must be fixed before real money or personal data is processed;
 * warn = accepted only with a documented reason.
 */
final class ReadinessCheck
{
    public const PASS = 'pass';

    public const WARN = 'warn';

    public const FAIL = 'fail';

    /** @return list<array{area: string, check: string, status: string, detail: string}> */
    public function run(): array
    {
        $results = [];
        $add = function (string $area, string $check, bool $ok, string $detail, string $otherwise = self::FAIL) use (&$results): void {
            $results[] = ['area' => $area, 'check' => $check, 'status' => $ok ? self::PASS : $otherwise, 'detail' => $detail];
        };

        $production = config('app.env') === 'production';
        $appUrl = (string) config('app.url');

        // --- Application -------------------------------------------------------------------
        $add('app', 'APP_ENV', in_array(config('app.env'), ['production', 'staging'], true), 'APP_ENV='.config('app.env'));
        $add('app', 'APP_DEBUG uit', ! config('app.debug'), config('app.debug') ? 'debugmodus toont stacktraces en configuratie' : 'uit');
        $key = (string) config('app.key');
        $add('app', 'APP_KEY', Str::startsWith($key, 'base64:') && strlen(base64_decode(substr($key, 7), true) ?: '') === 32, $key === '' ? 'niet ingesteld' : 'ingesteld');
        $add('app', 'APP_URL https', Str::startsWith($appUrl, 'https://'), $appUrl);
        $portal = (string) config('eventos.portal_url');
        $add('app', 'Portal-URL https', Str::startsWith($portal, 'https://'), $portal);

        // --- Sessions and authentication -----------------------------------------------------
        $add('auth', 'Sessiecookie secure', (bool) config('session.secure'), 'SESSION_SECURE_COOKIE');
        $add('auth', 'Sessiecookie httpOnly', (bool) config('session.http_only'), 'SESSION_HTTP_ONLY');
        $add('auth', 'SameSite lax of strict', in_array(config('session.same_site'), ['lax', 'strict'], true), 'SESSION_SAME_SITE='.config('session.same_site'));
        $add('auth', 'Sessies in database of redis', in_array(config('session.driver'), ['database', 'redis'], true), 'SESSION_DRIVER='.config('session.driver'));
        $stateful = array_filter((array) config('sanctum.stateful'));
        $local = array_filter($stateful, fn (string $h) => Str::startsWith($h, ['localhost', '127.0.0.1', '::1']));
        $add('auth', 'Geen localhost in SANCTUM_STATEFUL_DOMAINS', ! $production || $local === [], $local === [] ? implode(', ', $stateful) : 'bevat '.implode(', ', $local));
        $add('auth', 'Platform Admin IP-allowlist', (string) config('eventos.admin_ip_allowlist') !== '', 'EVENTOS_ADMIN_IP_ALLOWLIST', self::WARN);

        // --- Payments and money ---------------------------------------------------------------
        $sandbox = (bool) config('eventos.payments.providers.sandbox.enabled');
        $add('payments', 'Sandbox-betalingen uit', ! $production || ! $sandbox, $sandbox ? 'sandbox staat aan: iedereen kan gratis opwaarderen' : 'uit');
        $add('payments', 'Betaalprovider', ! $production || config('eventos.payments.default') !== 'sandbox', 'EVENTOS_PAYMENT_PROVIDER='.config('eventos.payments.default'));
        $add('payments', 'Snapshot-signeersleutel (offline)', (string) config('eventos.snapshot_signing_key') !== '', 'EVENTOS_SNAPSHOT_SIGNING_KEY');

        // --- Infrastructure ---------------------------------------------------------------------
        $add('infra', 'Database niet als root', config('database.connections.'.config('database.default').'.username') !== 'root', 'DB_USERNAME');
        $dbPassword = (string) config('database.connections.'.config('database.default').'.password');
        $add('infra', 'Sterk databasewachtwoord', strlen($dbPassword) >= 20 && ! in_array($dbPassword, ['secret', 'password', 'root'], true), strlen($dbPassword) >= 20 ? 'ingesteld' : 'te kort of standaard');
        $add('infra', 'Queue asynchroon', config('queue.default') !== 'sync', 'QUEUE_CONNECTION='.config('queue.default'));
        $add('infra', 'Gedeelde cache', in_array(config('cache.default'), ['redis', 'database', 'memcached'], true), 'CACHE_STORE='.config('cache.default'));
        $add('infra', 'Mail niet naar log', ! in_array(config('mail.default'), ['log', 'array'], true), 'MAIL_MAILER='.config('mail.default'));
        $add('infra', 'Logkanaal naar stderr of stack met stderr', $this->logsToStderr(), 'LOG_CHANNEL='.config('logging.default'), self::WARN);
        $add('infra', 'Back-upversleuteling ingesteld', (string) config('eventos.operations.backup_recipient') !== '', 'EVENTOS_BACKUP_RECIPIENT (publieke age-sleutel)', self::WARN);
        $add('infra', 'Healthcheck-token', strlen((string) config('eventos.operations.health_token')) >= 32, 'EVENTOS_HEALTH_TOKEN', self::WARN);

        // --- White-label ------------------------------------------------------------------------
        $add('white_label', 'TLS ask-token', strlen((string) config('eventos.white_label.tls_ask_token')) >= 32, 'EVENTOS_TLS_ASK_TOKEN (zonder token: geen eigen domeinen)', self::WARN);

        // --- Database state -------------------------------------------------------------------------
        try {
            $pending = $this->pendingMigrations();
            $add('database', 'Alle migraties uitgevoerd', $pending === 0, $pending === 0 ? 'ok' : "{$pending} openstaand");
        } catch (\Throwable $e) {
            $add('database', 'Database bereikbaar', false, class_basename($e));
        }

        return $results;
    }

    private function logsToStderr(): bool
    {
        $default = (string) config('logging.default');
        if ($default === 'stderr') {
            return true;
        }

        return $default === 'stack' && in_array('stderr', (array) config('logging.channels.stack.channels'), true);
    }

    private function pendingMigrations(): int
    {
        $migrator = app('migrator');
        $ran = DB::table('migrations')->pluck('migration')->all();
        $files = $migrator->getMigrationFiles(array_merge([database_path('migrations')], $migrator->paths()));

        return count(array_diff(array_keys($files), $ran));
    }
}
