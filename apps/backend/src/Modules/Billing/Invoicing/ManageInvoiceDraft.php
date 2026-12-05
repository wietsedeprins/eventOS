<?php

declare(strict_types=1);

namespace EventOS\Modules\Billing\Invoicing;

use EventOS\Modules\Audit\AuditLogger;
use EventOS\Modules\Billing\Models\InvoiceDraft;
use EventOS\Modules\Billing\Models\InvoiceDraftLine;
use EventOS\Modules\Identity\Models\User;
use EventOS\Shared\Exceptions\DomainRuleViolation;
use Illuminate\Support\Facades\DB;

/**
 * The only ways an invoice draft changes after it was prepared. Every step is explicit,
 * carries a reason where it changes an amount, and is audited. Approved drafts are final.
 */
final class ManageInvoiceDraft
{
    public function __construct(private readonly AuditLogger $audit) {}

    public function addAdjustment(InvoiceDraft $draft, string $description, int $amount, string $reason, User $by): InvoiceDraftLine
    {
        return DB::transaction(function () use ($draft, $description, $amount, $reason, $by): InvoiceDraftLine {
            $draft = $this->lockEditable($draft);
            $line = $draft->lines()->create([
                'kind' => InvoiceDraftLine::ADJUSTMENT,
                'description' => $description,
                'quantity' => '1.0000',
                'unit_amount' => $amount,
                'amount' => $amount,
                'reason' => $reason,
                'created_by_user_id' => $by->id,
            ]);
            $this->retotal($draft);
            $this->audit->record('billing.draft_adjusted', $draft, ['line' => $line->id, 'amount' => $amount, 'reason' => $reason], $draft->organization, $by);

            return $line;
        });
    }

    public function removeAdjustment(InvoiceDraft $draft, int $lineId, User $by): void
    {
        DB::transaction(function () use ($draft, $lineId, $by): void {
            $draft = $this->lockEditable($draft);
            $line = $draft->lines()->where('id', $lineId)->where('kind', InvoiceDraftLine::ADJUSTMENT)->first()
                ?? throw new DomainRuleViolation('line_not_found', 'Enkel manuele correctielijnen kunnen verwijderd worden.', 404);
            $line->delete();
            $this->retotal($draft);
            $this->audit->record('billing.draft_adjustment_removed', $draft, ['amount' => $line->amount, 'description' => $line->description], $draft->organization, $by);
        });
    }

    public function approve(InvoiceDraft $draft, ?string $externalReference, User $by): InvoiceDraft
    {
        return DB::transaction(function () use ($draft, $externalReference, $by): InvoiceDraft {
            $draft = $this->lockEditable($draft);
            [, $end] = PrepareInvoiceDrafts::bounds($draft->period);

            if ($end->isAfter(now())) {
                throw new DomainRuleViolation('period_not_ended', 'Een maand kan pas goedgekeurd worden na het einde van die maand.', 422);
            }

            $draft->forceFill([
                'status' => InvoiceDraft::APPROVED,
                'approved_at' => now(),
                'approved_by_user_id' => $by->id,
                'external_reference' => $externalReference,
            ])->save();
            $this->audit->record('billing.draft_approved', $draft, ['total' => $draft->total, 'currency' => $draft->currency, 'external_reference' => $externalReference], $draft->organization, $by);

            return $draft;
        });
    }

    /** Voiding is explicit and needs a reason; a new draft can then be prepared for the period. */
    public function void(InvoiceDraft $draft, string $reason, User $by): InvoiceDraft
    {
        return DB::transaction(function () use ($draft, $reason, $by): InvoiceDraft {
            $draft = InvoiceDraft::acrossTenants()->lockForUpdate()->findOrFail($draft->id);

            if ($draft->status === InvoiceDraft::VOID) {
                throw new DomainRuleViolation('draft_void', 'Deze factuurvoorbereiding is al vervallen.', 409);
            }

            $from = $draft->status;
            $draft->forceFill(['status' => InvoiceDraft::VOID, 'voided_at' => now(), 'void_reason' => $reason])->save();
            $this->audit->record('billing.draft_voided', $draft, ['from' => $from, 'total' => $draft->total, 'reason' => $reason], $draft->organization, $by);

            return $draft;
        });
    }

    private function lockEditable(InvoiceDraft $draft): InvoiceDraft
    {
        $draft = InvoiceDraft::acrossTenants()->with('organization')->lockForUpdate()->findOrFail($draft->id);

        if (! $draft->isEditable()) {
            throw new DomainRuleViolation('draft_not_editable', 'Een goedgekeurde of vervallen factuurvoorbereiding kan niet meer gewijzigd worden.', 409);
        }

        return $draft;
    }

    private function retotal(InvoiceDraft $draft): void
    {
        $draft->forceFill(['total' => (int) $draft->lines()->sum('amount')])->save();
    }
}
