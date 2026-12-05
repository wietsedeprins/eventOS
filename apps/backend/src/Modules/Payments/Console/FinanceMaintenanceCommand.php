<?php

declare(strict_types=1);

namespace EventOS\Modules\Payments\Console;

use EventOS\Modules\Edge\Actions\ManageAllocations;
use EventOS\Modules\Operations\Heartbeats;
use EventOS\Modules\Payments\Actions\ApplyPaymentUpdate;
use EventOS\Modules\Payments\Actions\RequestWalletRefund;
use EventOS\Modules\Payments\Data\ProviderPayment;
use EventOS\Modules\Payments\Enums\PaymentIntentStatus;
use EventOS\Modules\Payments\Enums\RefundStatus;
use EventOS\Modules\Payments\Enums\RefundType;
use EventOS\Modules\Payments\Finance\Reconciler;
use EventOS\Modules\Payments\Models\PaymentIntent;
use EventOS\Modules\Payments\Models\Refund;
use EventOS\Modules\Payments\PaymentProviderManager;
use EventOS\Modules\Tenancy\Models\Organization;
use EventOS\Modules\Wallet\Actions\ManageReservations;
use EventOS\Modules\Wallet\Models\WalletReservation;
use EventOS\Shared\Tenancy\TenantContext;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Periodic finance housekeeping (schedule every few minutes; safe to run concurrently,
 * every step is idempotent and row-locked):
 *  - open payments past their expiry are checked at the provider and closed;
 *  - payout refunds the provider never answered are retried;
 *  - expired offline reservations are released;
 *  - with --reconcile, a reconciliation is stored per organization.
 */
final class FinanceMaintenanceCommand extends Command
{
    protected $signature = 'eventos:finance:maintain {--reconcile : Also run a reconciliation per organization}';

    protected $description = 'Expire open payments, retry pending refunds, release expired reservations (and reconcile).';

    public function handle(TenantContext $tenant, PaymentProviderManager $providers, ApplyPaymentUpdate $apply, RequestWalletRefund $refunds, ManageReservations $reservations, ManageAllocations $allocations, Reconciler $reconciler, Heartbeats $heartbeats): int
    {
        $counts = ['payments' => 0, 'refunds' => 0, 'reservations' => 0, 'reconciliations' => 0];
        $discrepancies = 0;

        foreach (Organization::query()->orderBy('id')->cursor() as $organization) {
            $tenant->runAs($organization, function () use (&$counts, &$discrepancies, $organization, $providers, $apply, $refunds, $reservations, $allocations, $reconciler): void {
                PaymentIntent::query()
                    ->whereIn('status', [PaymentIntentStatus::Created->value, PaymentIntentStatus::Pending->value])
                    ->where('expires_at', '<', now())
                    ->each(function (PaymentIntent $intent) use (&$counts, $providers, $apply): void {
                        try {
                            $update = $intent->provider_reference !== null
                                ? $providers->provider($intent->provider)->getPayment($intent->provider_reference)
                                : new ProviderPayment('', PaymentIntentStatus::Expired, $intent->amount, $intent->currency);
                            if ($update->status === PaymentIntentStatus::Pending) {
                                return; // the provider still accepts it
                            }
                            $apply($intent, $update, 'expiry');
                            $counts['payments']++;
                        } catch (Throwable $e) {
                            report($e);
                        }
                    });

                Refund::query()->where('type', RefundType::Payout->value)->where('status', RefundStatus::Pending->value)
                    ->whereNull('provider_reference')->where('created_at', '<', now()->subMinute())
                    ->each(function (Refund $refund) use (&$counts, $refunds): void {
                        $refunds->execute($refund);
                        $counts['refunds']++;
                    });

                WalletReservation::query()->where('status', WalletReservation::ACTIVE)->whereNull('local_server_id')->where('expires_at', '<', now())
                    ->each(function (WalletReservation $reservation) use (&$counts, $reservations): void {
                        $reservations->release($reservation, WalletReservation::EXPIRED);
                        $counts['reservations']++;
                    });

                // Allocations held by a local server: only after the settle grace period, so
                // payments authorized before the expiry can still arrive (OFFLINE-PROTOCOL §9).
                WalletReservation::query()->where('status', WalletReservation::ACTIVE)->whereNotNull('local_server_id')
                    ->where('expires_at', '<', now()->subHours((int) config('eventos.edge.settle_grace_hours')))
                    ->each(function (WalletReservation $reservation) use (&$counts, $allocations): void {
                        $allocations->expire($reservation);
                        $counts['reservations']++;
                    });

                if ($this->option('reconcile')) {
                    $run = $reconciler->run();
                    $counts['reconciliations']++;
                    $discrepancies += $run->discrepancy_count;
                    if ($run->discrepancy_count > 0) {
                        $this->warn("Reconciliation {$run->uuid}: {$run->discrepancy_count} discrepancies.");
                        // Alerting reads critical log lines (docs/OPERATIONS.md §3.3). Ids and counts only.
                        Log::critical('finance.reconciliation_discrepancies', ['reconciliation' => $run->uuid, 'organization' => $organization->uuid, 'count' => $run->discrepancy_count]);
                    }
                }
            });
        }

        if ($this->option('reconcile')) {
            // Reached only when every organization was reconciled (an exception stops the run).
            $heartbeats->beat('reconciliation', ['organizations' => $counts['reconciliations'], 'discrepancies' => $discrepancies]);
        }

        $this->info(sprintf('Payments closed: %d, refunds retried: %d, reservations released: %d, reconciliations: %d.', ...array_values($counts)));

        return self::SUCCESS;
    }
}
