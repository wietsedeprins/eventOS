<?php

declare(strict_types=1);

namespace EventOS\Modules\Payments\Finance;

use EventOS\Modules\Audit\AuditLogger;
use EventOS\Modules\Identity\Models\User;
use EventOS\Modules\Payments\Models\FinancialDiscrepancy;
use EventOS\Modules\Payments\Models\FinancialReconciliation;
use EventOS\Shared\Exceptions\DomainRuleViolation;
use Illuminate\Support\Facades\DB;

/**
 * Register of reconciliation differences (Sprint 8).
 *
 * A reconciliation run registers every difference it found. Nothing here touches the ledger,
 * a wallet or a sale: a difference is never corrected automatically. It stays open until a
 * person resolves it with a note:
 *
 *  explained  the difference is understood and needs no booking (e.g. a written-off offline
 *             payment, a provider report under investigation);
 *  corrected  it was corrected through an auditable flow (conflict decision, refund, …) whose
 *             reference is recorded. The correction itself is never made here.
 *
 * A later run that no longer finds an open difference records cleared_at — it is still a
 * person who closes it. A difference whose numbers change is a new difference.
 */
final class DiscrepancyRegister
{
    public function __construct(private readonly AuditLogger $audit) {}

    /** @return array{new: int, seen_again: int, cleared: int} */
    public function register(FinancialReconciliation $run): array
    {
        $now = $run->completed_at ?? now();
        $seen = [];
        $new = 0;
        $again = 0;
        foreach ($run->discrepancies as $d) {
            $fingerprint = self::fingerprint($d);
            if (isset($seen[$fingerprint])) {
                continue;
            }
            $seen[$fingerprint] = true;
            /** @var FinancialDiscrepancy|null $existing */
            $existing = FinancialDiscrepancy::query()->where('fingerprint', $fingerprint)->first();
            if ($existing !== null) {
                $existing->forceFill([
                    'occurrences' => $existing->occurrences + 1,
                    'last_reconciliation_id' => $run->id,
                    'last_detected_at' => $now,
                    'cleared_at' => null,
                ])->save();
                $again++;

                continue;
            }
            $expected = $d['expected'] ?? null;
            $actual = $d['actual'] ?? null;
            FinancialDiscrepancy::query()->create([
                'event_id' => $this->eventOf((string) $d['check'], $d['reference'] ?? null),
                'check_code' => (string) $d['check'],
                'reference' => isset($d['reference']) ? mb_substr((string) $d['reference'], 0, 160) : null,
                'expected' => $expected !== null ? mb_substr((string) $expected, 0, 64) : null,
                'actual' => $actual !== null ? mb_substr((string) $actual, 0, 64) : null,
                'note' => isset($d['note']) ? mb_substr((string) $d['note'], 0, 255) : null,
                'difference' => is_int($expected) && is_int($actual) ? $actual - $expected : null,
                'fingerprint' => $fingerprint,
                'status' => FinancialDiscrepancy::OPEN,
                'occurrences' => 1,
                'first_reconciliation_id' => $run->id,
                'last_reconciliation_id' => $run->id,
                'first_detected_at' => $now,
                'last_detected_at' => $now,
            ]);
            $new++;
        }

        $cleared = FinancialDiscrepancy::query()->where('status', FinancialDiscrepancy::OPEN)->whereNull('cleared_at')
            ->whereNotIn('fingerprint', array_keys($seen) ?: [''])
            ->update(['cleared_at' => $now]);

        if ($new + $cleared > 0) {
            $this->audit->record('financial_discrepancy.registered', $run, ['new' => $new, 'seen_again' => $again, 'cleared' => $cleared], null, null);
        }

        return ['new' => $new, 'seen_again' => $again, 'cleared' => $cleared];
    }

    /** The only way a difference is closed: a person, a note, an audit entry. */
    public function resolve(FinancialDiscrepancy $discrepancy, string $resolution, string $note, ?string $correctionReference, User $user): FinancialDiscrepancy
    {
        if (! in_array($resolution, ['explained', 'corrected'], true)) {
            throw new DomainRuleViolation('invalid_resolution', 'Kies explained of corrected.', 422);
        }
        if ($resolution === 'corrected' && ($correctionReference === null || trim($correctionReference) === '')) {
            throw new DomainRuleViolation('correction_reference_required', 'Een correctie verwijst naar de auditeerbare boeking of beslissing die het verschil rechtzette.', 422);
        }

        $resolved = DB::transaction(function () use ($discrepancy, $resolution, $note, $correctionReference, $user): FinancialDiscrepancy {
            /** @var FinancialDiscrepancy $locked */
            $locked = FinancialDiscrepancy::query()->whereKey($discrepancy->id)->lockForUpdate()->firstOrFail();
            if ($locked->status !== FinancialDiscrepancy::OPEN) {
                throw new DomainRuleViolation('discrepancy_already_resolved', 'Dit verschil is al afgehandeld.', 409);
            }
            $locked->forceFill([
                'status' => FinancialDiscrepancy::RESOLVED,
                'resolution' => $resolution,
                'correction_reference' => $resolution === 'corrected' ? $correctionReference : null,
                'resolved_at' => now(),
                'resolved_by_user_id' => $user->id,
                'resolution_note' => $note,
            ])->save();

            return $locked;
        });

        $this->audit->record('financial_discrepancy.'.$resolution, $resolved, array_filter([
            'check' => $resolved->check_code,
            'reference' => $resolved->reference,
            'expected' => $resolved->expected,
            'actual' => $resolved->actual,
            'still_detected' => $resolved->cleared_at === null,
            'correction_reference' => $resolved->correction_reference,
            'note' => $note,
        ], fn ($v) => $v !== null), null, $user);

        return $resolved;
    }

    /** @param  array<string, mixed>  $d */
    public static function fingerprint(array $d): string
    {
        return hash('sha256', implode('|', [
            $d['check'] ?? '', $d['reference'] ?? '', json_encode($d['expected'] ?? null), json_encode($d['actual'] ?? null), $d['note'] ?? '',
        ]));
    }

    /** The event a difference belongs to, where its reference points at one. */
    private function eventOf(string $check, ?string $reference): ?int
    {
        if ($reference === null) {
            return null;
        }
        $uuid = explode(':', $reference)[0];
        $id = match ($check) {
            'wallet_projection' => DB::table('wallets')->where('uuid', $uuid)->value('event_id'),
            'sales' => DB::table('sales')->where('uuid', $uuid)->value('event_id'),
            'payment_bookings', 'payments_review' => DB::table('payment_intents as i')->join('wallets as w', 'w.id', '=', 'i.wallet_id')->where('i.uuid', $uuid)->value('w.event_id'),
            'offline_allocations' => DB::table('wallet_reservations as r')->join('wallets as w', 'w.id', '=', 'r.wallet_id')->where('r.uuid', $uuid)->value('w.event_id'),
            'offline_sync' => match (explode(':', $reference)[0]) {
                'quarantine' => DB::table('edge_sync_anomalies')->where('uuid', explode(':', $reference)[1] ?? '')->value('event_id'),
                'conflict' => DB::table('offline_transactions')->where('uuid', explode(':', $reference)[1] ?? '')->value('event_id'),
                default => DB::table('local_servers')->where('uuid', $uuid)->value('event_id'),
            },
            default => null,
        };

        return $id !== null ? (int) $id : null;
    }
}
