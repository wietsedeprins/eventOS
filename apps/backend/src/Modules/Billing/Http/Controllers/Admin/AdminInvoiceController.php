<?php

declare(strict_types=1);

namespace EventOS\Modules\Billing\Http\Controllers\Admin;

use EventOS\Modules\Billing\Http\Resources\InvoiceDraftResource;
use EventOS\Modules\Billing\Invoicing\ManageInvoiceDraft;
use EventOS\Modules\Billing\Invoicing\PrepareInvoiceDrafts;
use EventOS\Modules\Billing\Models\InvoiceDraft;
use EventOS\Modules\Billing\Models\InvoiceDraftLine;
use EventOS\Modules\Tenancy\Models\Organization;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpFoundation\StreamedResponse;

/** Billing preparation in the Platform Admin (docs/SAAS.md §5). Nothing is sent to customers. */
final class AdminInvoiceController
{
    public function index(Request $request): JsonResponse
    {
        $data = $request->validate([
            'period' => ['sometimes', 'regex:/^\d{4}-(0[1-9]|1[0-2])$/'],
            'status' => ['sometimes', Rule::in([InvoiceDraft::DRAFT, InvoiceDraft::APPROVED, InvoiceDraft::VOID])],
            'organization' => ['sometimes', 'uuid'],
        ]);
        $period = $data['period'] ?? now()->subMonthNoOverflow()->format('Y-m');

        $query = InvoiceDraft::acrossTenants()->with(['organization', 'lines'])
            ->where('period', $period)
            ->when(isset($data['status']), fn ($q) => $q->where('status', $data['status']))
            ->when(isset($data['organization']), fn ($q) => $q->whereIn('organization_id', Organization::query()->select('id')->where('uuid', $data['organization'])))
            ->orderByDesc('total');
        $drafts = $query->get();

        $all = InvoiceDraft::acrossTenants()->where('period', $period)->where('status', '<>', InvoiceDraft::VOID)->get();

        return response()->json([
            'data' => InvoiceDraftResource::collection($drafts)->resolve($request),
            'meta' => [
                'period' => $period,
                'totals' => [
                    'draft' => (int) $all->where('status', InvoiceDraft::DRAFT)->sum('total'),
                    'approved' => (int) $all->where('status', InvoiceDraft::APPROVED)->sum('total'),
                    'count_draft' => $all->where('status', InvoiceDraft::DRAFT)->count(),
                    'count_approved' => $all->where('status', InvoiceDraft::APPROVED)->count(),
                    'currency' => 'EUR',
                ],
            ],
        ]);
    }

    public function prepare(Request $request, PrepareInvoiceDrafts $prepare): JsonResponse
    {
        $data = $request->validate([
            'period' => ['required', 'regex:/^\d{4}-(0[1-9]|1[0-2])$/'],
            'organization' => ['sometimes', 'uuid'],
        ]);
        $only = isset($data['organization']) ? Organization::query()->where('uuid', $data['organization'])->firstOrFail() : null;

        return response()->json(['data' => $prepare->handle($data['period'], $request->user(), $only)]);
    }

    public function show(Request $request, string $draft): InvoiceDraftResource
    {
        return InvoiceDraftResource::make($this->find($draft)->load(['organization', 'lines']));
    }

    public function approve(Request $request, string $draft, ManageInvoiceDraft $manage): InvoiceDraftResource
    {
        $data = $request->validate(['external_reference' => ['sometimes', 'nullable', 'string', 'max:64']]);

        return InvoiceDraftResource::make($manage->approve($this->find($draft), $data['external_reference'] ?? null, $request->user())->load(['organization', 'lines']));
    }

    public function void(Request $request, string $draft, ManageInvoiceDraft $manage): InvoiceDraftResource
    {
        $data = $request->validate(['reason' => ['required', 'string', 'max:255']]);

        return InvoiceDraftResource::make($manage->void($this->find($draft), $data['reason'], $request->user())->load(['organization', 'lines']));
    }

    public function addAdjustment(Request $request, string $draft, ManageInvoiceDraft $manage): JsonResponse
    {
        $data = $request->validate([
            'description' => ['required', 'string', 'max:255'],
            'amount' => ['required', 'integer', 'min:-100000000', 'max:100000000', 'not_in:0'],
            'reason' => ['required', 'string', 'max:255'],
        ]);
        $model = $this->find($draft);
        $manage->addAdjustment($model, $data['description'], (int) $data['amount'], $data['reason'], $request->user());

        return InvoiceDraftResource::make($model->refresh()->load(['organization', 'lines']))->response()->setStatusCode(201);
    }

    public function removeAdjustment(Request $request, string $draft, int $line, ManageInvoiceDraft $manage): InvoiceDraftResource
    {
        $model = $this->find($draft);
        $manage->removeAdjustment($model, $line, $request->user());

        return InvoiceDraftResource::make($model->refresh()->load(['organization', 'lines']));
    }

    /** CSV of the approved drafts of one period, one row per line, for the accounting system. */
    public function export(Request $request): StreamedResponse
    {
        $data = $request->validate(['period' => ['required', 'regex:/^\d{4}-(0[1-9]|1[0-2])$/']]);
        $drafts = InvoiceDraft::acrossTenants()->with(['organization', 'lines'])
            ->where('period', $data['period'])->where('status', InvoiceDraft::APPROVED)->orderBy('id')->get();

        return response()->streamDownload(function () use ($drafts): void {
            $out = fopen('php://output', 'w');
            fputcsv($out, ['period', 'draft_id', 'external_reference', 'customer', 'legal_name', 'vat_number', 'country', 'line_kind', 'description', 'quantity', 'unit_amount_cents', 'amount_cents', 'currency', 'draft_total_cents']);
            foreach ($drafts as $draft) {
                foreach ($draft->lines as $line) {
                    /** @var InvoiceDraftLine $line */
                    fputcsv($out, array_map(self::cell(...), [
                        $draft->period, $draft->uuid, $draft->external_reference, $draft->organization->name, $draft->organization->legal_name,
                        $draft->organization->vat_number, $draft->organization->country, $line->kind, $line->description,
                        $line->quantity, $line->unit_amount, $line->amount, $draft->currency, $draft->total,
                    ]));
                }
            }
            fclose($out);
        }, "eventos-billing-{$data['period']}.csv", ['Content-Type' => 'text/csv; charset=UTF-8']);
    }

    /** Neutralises spreadsheet formulas in customer-controlled text (CSV injection). */
    private static function cell(mixed $value): string
    {
        $value = (string) $value;

        return preg_match('/^[=+\-@\t\r]/', $value) === 1 && ! is_numeric($value) ? "'".$value : $value;
    }

    private function find(string $uuid): InvoiceDraft
    {
        return InvoiceDraft::acrossTenants()->where('uuid', $uuid)->firstOrFail();
    }
}
