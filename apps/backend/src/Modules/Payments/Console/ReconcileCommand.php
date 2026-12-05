<?php

declare(strict_types=1);

namespace EventOS\Modules\Payments\Console;

use EventOS\Modules\Payments\Finance\Reconciler;
use EventOS\Modules\Tenancy\Models\Organization;
use EventOS\Shared\Tenancy\TenantContext;
use Illuminate\Console\Command;

/**
 * Reconciliation only (docs/FINANCIAL-CONTROLS.md §3): runs the eleven checks for every
 * organization (or one) and stores the result in the discrepancy register. Unlike
 * eventos:finance:maintain it never contacts a payment provider, never moves money, sends no
 * alerts and writes no heartbeat, so it is safe on a restored copy (restore test) and for an
 * ad-hoc check by finance. Nothing is ever corrected (ADR-0009).
 */
final class ReconcileCommand extends Command
{
    protected $signature = 'eventos:finance:reconcile
        {--organization= : Only this organization (uuid)}
        {--json : Machine-readable output}
        {--fail-on-discrepancies : Exit 1 when any difference is found}';

    protected $description = 'Reconcile ledger, wallets, payments and offline sync (read-only towards providers)';

    public function handle(TenantContext $tenant, Reconciler $reconciler): int
    {
        $rows = [];
        $query = Organization::query()->orderBy('id')
            ->when($this->option('organization'), fn ($q, $uuid) => $q->where('uuid', $uuid));

        foreach ($query->cursor() as $organization) {
            $run = $tenant->runAs($organization, fn () => $reconciler->run());
            $rows[] = [
                'organization' => $organization->uuid,
                'reconciliation' => $run->uuid,
                'discrepancies' => (int) $run->discrepancy_count,
                'journal_entries' => (int) ($run->totals['journal_entries'] ?? 0),
            ];
        }

        $total = array_sum(array_column($rows, 'discrepancies'));
        if ($this->option('json')) {
            $this->line((string) json_encode(['organizations' => $rows, 'discrepancies' => $total], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
        } else {
            $this->table(['Organization', 'Reconciliation', 'Discrepancies', 'Journal entries'], $rows);
            $this->line("Total discrepancies: {$total}");
        }

        return $total > 0 && $this->option('fail-on-discrepancies') ? self::FAILURE : self::SUCCESS;
    }
}
