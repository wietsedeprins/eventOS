<?php

declare(strict_types=1);

namespace EventOS\Modules\Privacy\Console;

use EventOS\Modules\Identity\Models\Visitor;
use EventOS\Modules\Operations\Heartbeats;
use EventOS\Modules\Privacy\EraseVisitor;
use EventOS\Shared\Exceptions\DomainRuleViolation;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Applies the retention periods of docs/GDPR.md §3 (config eventos.privacy). Deletes or
 * anonymises personal data that is no longer needed; never touches financial records.
 * Idempotent; scheduled daily. --dry-run counts without changing anything.
 */
final class PrunePersonalDataCommand extends Command
{
    protected $signature = 'eventos:privacy:prune {--dry-run : Count only}';

    protected $description = 'Apply the retention periods for personal data';

    private const MIN_VISITOR_INACTIVE_MONTHS = 6;

    public function handle(EraseVisitor $erase, Heartbeats $heartbeats): int
    {
        $c = config('eventos.privacy');
        $dry = (bool) $this->option('dry-run');
        if ($c['visitor_inactive_months'] !== null && (int) $c['visitor_inactive_months'] < self::MIN_VISITOR_INACTIVE_MONTHS) {
            // A typo (0, 1) would anonymise active visitors: refuse instead of guessing.
            $this->error('EVENTOS_RETENTION_VISITOR_INACTIVE_MONTHS must be empty or at least '.self::MIN_VISITOR_INACTIVE_MONTHS.'.');

            return self::INVALID;
        }
        $tokenCutoff = now()->subDays((int) $c['token_grace_days']);

        $steps = [
            'access_log' => DB::table('personal_data_access_logs')->where('occurred_at', '<', now()->subMonths((int) $c['access_log_months'])),
            'audit_ip' => DB::table('audit_logs')->where('created_at', '<', now()->subMonths((int) $c['audit_ip_months']))
                ->where(fn ($q) => $q->whereNotNull('ip')->orWhereNotNull('user_agent')),
            'sessions' => DB::table('sessions')->where('last_activity', '<', now()->subMinutes((int) config('session.lifetime'))->getTimestamp()),
            'personal_access_tokens' => DB::table('personal_access_tokens')->whereNotNull('expires_at')->where('expires_at', '<', $tokenCutoff),
            'visitor_refresh_tokens' => DB::table('visitor_refresh_tokens')->where(fn ($q) => $q->where('expires_at', '<', $tokenCutoff)->orWhere('revoked_at', '<', $tokenCutoff)),
            'password_resets' => DB::table('password_reset_tokens')->where('created_at', '<', now()->subDay()),
            'visitor_password_resets' => DB::table('visitor_password_reset_tokens')->where('created_at', '<', now()->subDay()),
            'push_devices' => DB::table('push_devices')->where(fn ($q) => $q->where('last_seen_at', '<', now()->subMonths((int) $c['push_device_inactive_months']))
                ->orWhere(fn ($q) => $q->whereNull('last_seen_at')->where('created_at', '<', now()->subMonths((int) $c['push_device_inactive_months'])))),
        ];

        $counts = [];
        foreach ($steps as $name => $query) {
            if ($dry) {
                $counts[$name] = $query->count();

                continue;
            }
            $counts[$name] = $name === 'audit_ip'
                ? $query->update(['ip' => null, 'user_agent' => null])
                : $query->delete();
        }

        $counts['visitors_anonymised'] = 0;
        if ($c['visitor_inactive_months'] !== null) {
            $cutoff = now()->subMonths((int) $c['visitor_inactive_months']);
            Visitor::query()->whereNull('anonymized_at')
                ->where(fn ($q) => $q->where('last_login_at', '<', $cutoff)->orWhere(fn ($q) => $q->whereNull('last_login_at')->where('created_at', '<', $cutoff)))
                ->orderBy('id')
                ->each(function (Visitor $visitor) use ($dry, $erase, &$counts): void {
                    try {
                        if (! $dry) {
                            $erase->handle($visitor);
                        }
                        $counts['visitors_anonymised']++;
                    } catch (DomainRuleViolation) {
                        // Money still owed: kept until it is paid back.
                    }
                });
        }

        foreach ($counts as $name => $count) {
            $this->line(sprintf('%-26s %d', $name, $count));
        }
        if (! $dry) {
            $heartbeats->beat('privacy_prune', array_map('intval', $counts));
        }

        return self::SUCCESS;
    }
}
