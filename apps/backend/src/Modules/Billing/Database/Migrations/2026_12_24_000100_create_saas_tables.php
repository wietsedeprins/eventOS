<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * SaaS commercialisation (docs/SAAS.md): modules per plan, per-customer overrides,
 * daily usage snapshots and invoice drafts (billing preparation, never sent automatically).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('plans', function (Blueprint $table): void {
            $table->json('modules')->nullable()->after('limits');
            // Platform fee on the card-free (cashless) volume processed: basis points, 150 = 1.50 %.
            $table->unsignedSmallInteger('transaction_fee_bps')->default(0)->after('modules');
            $table->unsignedSmallInteger('sort_order')->default(0)->after('transaction_fee_bps');
        });

        // Existing plans keep every module: nothing changes for current customers.
        DB::table('plans')->update(['modules' => json_encode(['pos', 'cashless', 'offline', 'experience', 'push', 'white_label', 'branded_app'])]);

        Schema::table('subscriptions', function (Blueprint $table): void {
            $table->string('status_reason', 255)->nullable()->after('status');
            $table->timestamp('status_changed_at')->nullable()->after('status_reason');
        });

        // Per-customer exceptions on top of the plan, set in the Platform Admin (audited).
        Schema::create('organization_module_overrides', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('organization_id')->constrained('organizations')->cascadeOnDelete();
            $table->string('module', 32);
            $table->boolean('enabled');
            $table->string('reason', 255)->nullable();
            $table->foreignId('set_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->unique(['organization_id', 'module']);
        });

        Schema::create('organization_limit_overrides', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('organization_id')->constrained('organizations')->cascadeOnDelete();
            $table->string('limit_key', 32);
            $table->unsignedInteger('value')->nullable(); // null = unlimited
            $table->string('reason', 255)->nullable();
            $table->foreignId('set_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->unique(['organization_id', 'limit_key']);
        });

        // One row per customer per day (eventos:usage:snapshot). Facts, not invoices.
        Schema::create('organization_usage_daily', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('organization_id')->constrained('organizations')->cascadeOnDelete();
            $table->date('day');
            $table->unsignedInteger('members');
            $table->unsignedInteger('events');
            $table->unsignedInteger('events_live');
            $table->unsignedInteger('terminals');
            $table->unsignedInteger('sales_count');
            $table->unsignedBigInteger('sales_volume'); // minor units, gross minus refunds
            $table->unsignedBigInteger('topup_volume');
            $table->unsignedInteger('wallets_created');
            $table->char('currency', 3)->default('EUR');
            $table->timestamps();
            $table->unique(['organization_id', 'day']);
            $table->index('day');
        });

        Schema::create('invoice_drafts', function (Blueprint $table): void {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('organization_id')->constrained('organizations')->restrictOnDelete();
            $table->char('period', 7); // YYYY-MM
            $table->string('status', 16); // draft | approved | void
            $table->char('currency', 3);
            $table->bigInteger('total'); // excl. VAT, minor units; adjustments may be negative
            $table->json('basis'); // the figures the lines were computed from (subscriptions, volume)
            $table->timestamp('generated_at');
            $table->timestamp('approved_at')->nullable();
            $table->foreignId('approved_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('voided_at')->nullable();
            $table->string('void_reason', 255)->nullable();
            $table->string('external_reference', 64)->nullable(); // invoice number in the accounting system
            $table->timestamps();

            // At most one non-void draft per customer and period.
            $table->unsignedTinyInteger('is_open')->nullable()->storedAs("IF(status <> 'void', 1, NULL)");
            $table->unique(['organization_id', 'period', 'is_open']);
            $table->index(['period', 'status']);
        });

        Schema::create('invoice_draft_lines', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('invoice_draft_id')->constrained('invoice_drafts')->cascadeOnDelete();
            $table->string('kind', 24); // plan | transaction_fee | adjustment
            $table->string('description', 255);
            $table->decimal('quantity', 12, 4);
            $table->bigInteger('unit_amount');
            $table->bigInteger('amount');
            $table->string('reason', 255)->nullable(); // required for adjustments
            $table->foreignId('created_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('invoice_draft_lines');
        Schema::dropIfExists('invoice_drafts');
        Schema::dropIfExists('organization_usage_daily');
        Schema::dropIfExists('organization_limit_overrides');
        Schema::dropIfExists('organization_module_overrides');
        Schema::table('subscriptions', fn (Blueprint $table) => $table->dropColumn(['status_reason', 'status_changed_at']));
        Schema::table('plans', fn (Blueprint $table) => $table->dropColumn(['modules', 'transaction_fee_bps', 'sort_order']));
    }
};
