<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * Sprint 4 recorded free-form `purchases` without a terminal. From Sprint 5 every sale is
 * a `sales` row linked to an event, organization, terminal and journal entry. Existing
 * purchases (if any) move to a "Migratie" point of sale + terminal per event; refunds now
 * point at the sale.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('refunds', function (Blueprint $table) {
            $table->unsignedBigInteger('sale_id')->nullable()->after('type');
            $table->json('items')->nullable()->after('sale_id'); // refunded lines: [{item, quantity, amount}]
            $table->foreign(['organization_id', 'sale_id'])->references(['organization_id', 'id'])->on('sales')->restrictOnDelete();
        });

        $this->migratePurchases();

        $foreignKeys = array_column(Schema::getForeignKeys('refunds'), 'name');
        Schema::table('refunds', function (Blueprint $table) use ($foreignKeys) {
            if (in_array('refunds_organization_id_purchase_id_foreign', $foreignKeys, true)) {
                $table->dropForeign(['organization_id', 'purchase_id']);
            }
            $table->dropColumn('purchase_id');
        });
        DB::table('refunds')->where('type', 'purchase')->update(['type' => 'sale']);

        Schema::dropIfExists('purchases');
    }

    private function migratePurchases(): void
    {
        $terminals = [];
        foreach (DB::table('purchases')->orderBy('id')->get() as $purchase) {
            $key = $purchase->organization_id.':'.$purchase->event_id;
            if (! isset($terminals[$key])) {
                $posId = DB::table('points_of_sale')->insertGetId([
                    'uuid' => (string) Str::uuid7(), 'organization_id' => $purchase->organization_id, 'event_id' => $purchase->event_id,
                    'name' => 'Migratie (Sprint 4)', 'type' => 'other', 'is_active' => false, 'created_at' => now(), 'updated_at' => now(),
                ]);
                $terminals[$key] = ['pos' => $posId, 'terminal' => DB::table('terminals')->insertGetId([
                    'uuid' => (string) Str::uuid7(), 'organization_id' => $purchase->organization_id, 'event_id' => $purchase->event_id,
                    'point_of_sale_id' => $posId, 'name' => 'Migratie', 'status' => 'disabled', 'created_at' => now(), 'updated_at' => now(),
                ]), 'number' => 0];
            }
            $terminals[$key]['number']++;

            $saleId = DB::table('sales')->insertGetId([
                'uuid' => $purchase->uuid, 'organization_id' => $purchase->organization_id, 'event_id' => $purchase->event_id,
                'point_of_sale_id' => $terminals[$key]['pos'], 'terminal_id' => $terminals[$key]['terminal'], 'number' => $terminals[$key]['number'],
                'wallet_id' => $purchase->wallet_id, 'user_id' => $purchase->recorded_by_user_id, 'amount' => $purchase->amount,
                'vat_amount' => $purchase->vat_amount, 'deposit_amount' => $purchase->deposit_amount, 'refunded_amount' => $purchase->refunded_amount,
                'currency' => $purchase->currency, 'status' => $purchase->status, 'idempotency_key' => $purchase->idempotency_key,
                'journal_entry_id' => $purchase->journal_entry_id, 'created_at' => $purchase->created_at, 'updated_at' => $purchase->updated_at,
            ]);
            foreach (json_decode($purchase->lines, true) ?? [] as $line) {
                DB::table('sale_items')->insert([
                    'organization_id' => $purchase->organization_id, 'sale_id' => $saleId, 'description' => mb_substr((string) $line['description'], 0, 120),
                    'quantity' => $line['quantity'], 'unit_price' => $line['unit_price'], 'vat_rate' => (string) $line['vat_rate'],
                    'deposit' => $line['deposit'] ?? 0, 'line_total' => $line['total'], 'vat_amount' => $line['vat'], 'created_at' => $purchase->created_at,
                ]);
            }
            DB::table('refunds')->where('purchase_id', $purchase->id)->update(['sale_id' => $saleId]);
        }
        foreach ($terminals as $t) {
            DB::table('terminals')->where('id', $t['terminal'])->update(['last_sale_number' => $t['number']]);
        }
    }

    public function down(): void
    {
        Schema::create('purchases', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->unsignedBigInteger('organization_id');
            $table->unsignedBigInteger('event_id');
            $table->unsignedBigInteger('wallet_id');
            $table->unsignedBigInteger('amount');
            $table->unsignedBigInteger('vat_amount');
            $table->unsignedBigInteger('deposit_amount');
            $table->unsignedBigInteger('refunded_amount')->default(0);
            $table->char('currency', 3);
            $table->json('lines');
            $table->string('status', 24)->default('completed');
            $table->string('idempotency_key', 64);
            $table->string('point_of_sale', 80)->nullable();
            $table->unsignedBigInteger('journal_entry_id');
            $table->foreignId('recorded_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->unique(['organization_id', 'idempotency_key']);
            $table->unique(['organization_id', 'id']);
        });
        DB::table('refunds')->where('type', 'sale')->update(['type' => 'purchase']);
        Schema::table('refunds', function (Blueprint $table) {
            $table->dropForeign(['organization_id', 'sale_id']);
            $table->dropColumn(['sale_id', 'items']);
            $table->unsignedBigInteger('purchase_id')->nullable()->after('type');
            $table->foreign(['organization_id', 'purchase_id'])->references(['organization_id', 'id'])->on('purchases')->restrictOnDelete();
        });
        // Sales recorded from Sprint 5 on stay in `sales` (rolled back with the previous migration).
    }
};
