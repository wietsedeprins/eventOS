<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Payment engine: payment intents at a (swappable) payment provider, the webhook inbox and
 * refunds. No card data is ever stored: only the provider's references and, at most, the card
 * brand and last four digits.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('payment_intents', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->unsignedBigInteger('organization_id');
            $table->unsignedBigInteger('wallet_id');
            $table->unsignedBigInteger('topup_id')->unique();  // one payment attempt per top-up
            $table->string('provider', 32);
            $table->string('provider_reference', 128)->nullable();
            $table->unsignedBigInteger('amount');
            $table->unsignedBigInteger('refunded_amount')->default(0); // pending + succeeded refunds
            $table->char('currency', 3);
            $table->string('status', 16);                     // created | pending | succeeded | failed | cancelled | expired
            $table->string('checkout_url', 2048)->nullable();
            $table->json('payment_method')->nullable();       // {brand, last4} only
            $table->string('failure_code', 64)->nullable();
            $table->boolean('requires_review')->default(false); // provider reported something we could not apply
            $table->timestamp('succeeded_at')->nullable();
            $table->timestamp('expires_at')->nullable();
            $table->timestamps();

            $table->unique(['provider', 'provider_reference']);
            $table->unique(['organization_id', 'id']);
            $table->index(['wallet_id', 'status']);
            $table->foreign(['organization_id', 'wallet_id'])->references(['organization_id', 'id'])->on('wallets')->restrictOnDelete();
            $table->foreign('topup_id')->references('id')->on('topups')->restrictOnDelete();
        });

        Schema::create('refunds', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->unsignedBigInteger('organization_id');
            $table->unsignedBigInteger('wallet_id');
            $table->string('type', 16);                       // purchase | payout
            $table->unsignedBigInteger('purchase_id')->nullable();
            $table->unsignedBigInteger('payment_intent_id')->nullable();
            $table->uuid('request_uuid');                     // groups the rows of one refund request
            $table->unsignedBigInteger('amount');
            $table->char('currency', 3);
            $table->string('status', 16);                     // pending | succeeded | failed
            $table->string('reason', 160)->nullable();
            $table->string('provider', 32)->nullable();
            $table->string('provider_reference', 128)->nullable();
            $table->string('failure_code', 64)->nullable();
            $table->string('idempotency_key', 64);
            $table->unsignedBigInteger('journal_entry_id')->nullable();          // reservation or purchase reversal
            $table->unsignedBigInteger('settlement_journal_entry_id')->nullable(); // payout executed / returned
            $table->string('requested_by_type', 16);          // user | visitor
            $table->uuid('requested_by_uuid');
            $table->timestamp('completed_at')->nullable();
            $table->timestamps();

            $table->unique(['wallet_id', 'idempotency_key', 'payment_intent_id']);
            $table->unique(['provider', 'provider_reference']);
            $table->unique(['organization_id', 'id']);
            $table->index(['wallet_id', 'id']);
            $table->index(['request_uuid']);
            $table->foreign(['organization_id', 'wallet_id'])->references(['organization_id', 'id'])->on('wallets')->restrictOnDelete();
            $table->foreign(['organization_id', 'purchase_id'])->references(['organization_id', 'id'])->on('purchases')->restrictOnDelete();
            $table->foreign(['organization_id', 'payment_intent_id'])->references(['organization_id', 'id'])->on('payment_intents')->restrictOnDelete();
            $table->foreign(['organization_id', 'journal_entry_id'])->references(['organization_id', 'id'])->on('journal_entries')->restrictOnDelete();
            $table->foreign(['organization_id', 'settlement_journal_entry_id'], 'refunds_settlement_entry_fk')->references(['organization_id', 'id'])->on('journal_entries')->restrictOnDelete();
        });

        // Inbox of provider notifications. A provider event is processed at most once.
        Schema::create('payment_webhooks', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->string('provider', 32);
            $table->string('provider_event_id', 128)->nullable(); // null when the signature was invalid
            $table->string('event_type', 64)->nullable();
            $table->foreignId('organization_id')->nullable()->constrained('organizations')->restrictOnDelete();
            $table->foreignId('payment_intent_id')->nullable()->constrained('payment_intents')->restrictOnDelete();
            $table->foreignId('refund_id')->nullable()->constrained('refunds')->restrictOnDelete();
            $table->boolean('signature_valid');
            $table->json('payload')->nullable();             // sanitized: never card numbers
            $table->string('status', 16);                     // received | processed | ignored | rejected | failed
            $table->string('error', 255)->nullable();
            $table->unsignedInteger('deliveries')->default(1);
            $table->string('ip', 45)->nullable();
            $table->timestamp('received_at', 6);
            $table->timestamp('processed_at', 6)->nullable();

            $table->unique(['provider', 'provider_event_id']);
            $table->index(['status', 'received_at']);
        });

        // Result of a reconciliation run: ledger vs projections vs payment provider.
        Schema::create('financial_reconciliations', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('organization_id')->constrained('organizations')->restrictOnDelete();
            $table->unsignedBigInteger('event_id')->nullable();
            $table->string('status', 16);                     // balanced | discrepancies
            $table->json('totals');                           // per check: expected / actual amounts
            $table->json('discrepancies');                    // list of {check, reference, expected, actual}
            $table->unsignedInteger('discrepancy_count')->default(0);
            $table->unsignedBigInteger('last_journal_entry_id')->nullable(); // ledger position checked
            $table->foreignId('run_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('started_at', 6);
            $table->timestamp('completed_at', 6)->nullable();
            $table->timestamps();

            $table->index(['organization_id', 'id']);
            $table->foreign(['organization_id', 'event_id'])->references(['organization_id', 'id'])->on('events')->restrictOnDelete();
        });

        if (in_array(DB::getDriverName(), ['mysql', 'mariadb'], true)) {
            DB::statement('ALTER TABLE payment_intents ADD CONSTRAINT payment_intents_amounts CHECK (amount > 0 AND refunded_amount <= amount)');
            DB::statement('ALTER TABLE refunds ADD CONSTRAINT refunds_amount_positive CHECK (amount > 0)');
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('financial_reconciliations');
        Schema::dropIfExists('payment_webhooks');
        Schema::dropIfExists('refunds');
        Schema::dropIfExists('payment_intents');
    }
};
